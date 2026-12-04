<?php

namespace App\Services\AirQuality\Eea;

use App\DTOs\AirQuality\Eea\CityAlias;
use App\DTOs\AirQuality\Eea\FileImportResult;
use App\DTOs\AirQuality\Eea\IngestionContext;
use App\DTOs\AirQuality\Eea\RemoteFileMetadata;
use App\DTOs\AirQuality\Eea\StoredSourceFile;
use App\DTOs\AirQuality\Eea\SyncResult;
use App\Providers\AirQuality\Contracts\EeaAirQualityProvider;
use App\Providers\AirQuality\Contracts\ParquetMeasurementReader;
use App\Repositories\Contracts\EeaIngestionRepository;
use App\Repositories\Contracts\MeasurementRepository;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class SyncEeaAirQualityService
{
    private const BATCH_SIZE = 500;

    public function __construct(
        private readonly EeaAirQualityProvider $provider,
        private readonly EeaIngestionRepository $ingestionRepository,
        private readonly MeasurementRepository $measurementRepository,
        private readonly ParquetMeasurementReader $parquetReader,
        private readonly EeaFileValidator $fileValidator,
        private readonly EeaMeasurementNormalizer $normalizer,
    ) {}

    public function sync(string $datasetCode): SyncResult
    {
        if (! in_array($datasetCode, ['e1a', 'e2a'], true)) {
            throw new RuntimeException('Supported EEA dataset codes are e1a and e2a.');
        }

        $context = $this->ingestionRepository->getContext($datasetCode);

        if (! $context) {
            throw new RuntimeException("EEA {$datasetCode} reference data is missing. Run php artisan db:seed first.");
        }

        $runId = $this->ingestionRepository->startRun($context->sourceId, $context->datasetId);
        $stats = [
            'cities_checked' => 0,
            'files_discovered' => 0,
            'files_downloaded' => 0,
            'files_unchanged' => 0,
            'rows_seen' => 0,
            'rows_stored' => 0,
            'rows_rejected' => 0,
            'errors' => [],
            'city_results' => [],
        ];

        try {
            foreach ($context->cities as $city) {
                $stats['cities_checked']++;

                try {
                    $urls = $this->provider->discoverParquetUrls($city->externalName, $context->externalDatasetId);
                    $stats['files_discovered'] += count($urls);
                    $stats['city_results'][$city->externalName] = ['files' => count($urls)];

                    foreach ($urls as $url) {
                        try {
                            $this->syncFile($url, $city, $context, $runId, $stats);
                        } catch (Throwable $exception) {
                            $stats['errors'][] = $city->externalName.': '.$exception->getMessage();
                        }
                    }
                } catch (Throwable $exception) {
                    $stats['errors'][] = $city->externalName.': '.$exception->getMessage();
                }

                usleep(300_000);
            }
        } catch (Throwable $exception) {
            $stats['errors'][] = 'Sync failed: '.$exception->getMessage();
            $this->finishRun($runId, $stats, 'failed');

            throw $exception;
        }

        $result = $this->result($runId, $stats);
        $this->ingestionRepository->finishRun(
            $runId,
            $result->succeeded() ? 'completed' : 'completed_with_errors',
            $result,
        );

        return $result;
    }

    private function syncFile(
        string $url,
        CityAlias $city,
        IngestionContext $context,
        int $runId,
        array &$stats,
    ): void {
        $file = $this->fileValidator->fromUrl($url);
        $samplingPointId = $this->ingestionRepository->upsertSamplingPoint(
            $context->sourceId,
            $city->cityId,
            $file->samplingPointId,
        );
        $remote = $this->provider->remoteMetadata($url);
        $latest = $this->ingestionRepository->findLatestFile($context->datasetId, $file->filename);

        if ($remote->etag !== null && $latest?->etag === $remote->etag
            && $latest->status === 'processed' && Storage::disk('local')->exists($latest->archiveUri)) {
            $stats['files_unchanged']++;

            return;
        }

        if ($remote->etag !== null && $latest?->etag === $remote->etag
            && Storage::disk('local')->exists($latest->archiveUri)) {
            $sourceFile = $latest;
        } else {
            $sourceFile = $this->downloadAndArchive($url, $file->filename, $context, $runId, $remote);
            $stats['files_downloaded']++;
        }

        if ($sourceFile->status === 'processed') {
            $stats['files_unchanged']++;

            return;
        }

        $path = Storage::disk('local')->path($sourceFile->archiveUri);

        if (! is_file($path)) {
            throw new RuntimeException('The archived Parquet file is missing from local storage.');
        }

        $fileStats = ['rows_seen' => 0, 'rows_stored' => 0, 'rows_rejected' => 0];

        try {
            $importResult = $this->importFile(
                $path,
                $sourceFile->id,
                $samplingPointId,
                $file->expectedSamplingPoint,
                $context,
                $stats,
                $fileStats,
            );
            $this->ingestionRepository->updateFileImportState(
                $sourceFile->id,
                'processed',
                $importResult->rowsSeen,
                $importResult->rowsStored,
                $importResult->rowsRejected,
            );
            $stats['city_results'][$city->externalName]['processed'][] = $file->filename;
        } catch (Throwable $exception) {
            $this->ingestionRepository->updateFileImportState(
                $sourceFile->id,
                'processing_failed',
                $fileStats['rows_seen'],
                $fileStats['rows_stored'],
                $fileStats['rows_rejected'],
                $exception->getMessage(),
            );

            throw $exception;
        }
    }

    private function downloadAndArchive(
        string $url,
        string $filename,
        IngestionContext $context,
        int $runId,
        RemoteFileMetadata $remote,
    ): StoredSourceFile {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'eea-');

        if ($temporaryPath === false) {
            throw new RuntimeException('Could not create a temporary download file.');
        }

        try {
            $this->provider->downloadTo($url, $temporaryPath);

            if (! $this->fileValidator->isParquetFile($temporaryPath)) {
                throw new RuntimeException('Downloaded response is empty or is not a valid Parquet file.');
            }

            $sha256 = hash_file('sha256', $temporaryPath);

            if ($sha256 === false) {
                throw new RuntimeException('Could not calculate the downloaded file checksum.');
            }

            $existing = $this->ingestionRepository->findFileByHash($context->datasetId, $sha256);

            if ($existing && Storage::disk('local')->exists($existing->archiveUri)) {
                return $existing;
            }

            $archiveUri = sprintf('eea/%s/%s/%s', $context->datasetCode, $sha256, $filename);
            $stream = fopen($temporaryPath, 'rb');

            if ($stream === false) {
                throw new RuntimeException('Could not open the Parquet file for archiving.');
            }

            try {
                $stored = Storage::disk('local')->put($archiveUri, $stream);
            } finally {
                fclose($stream);
            }

            $size = filesize($temporaryPath);

            if (! $stored || ! $this->verifyArchive($archiveUri, $sha256, $size)) {
                throw new RuntimeException('The archived Parquet file failed checksum or size verification.');
            }

            if ($existing) {
                return $existing;
            }

            return $this->ingestionRepository->recordDownloadedFile(
                $runId,
                $context->datasetId,
                $filename,
                $url,
                $sha256,
                $remote->etag,
                $remote->lastModified,
                $size,
                $archiveUri,
            );
        } finally {
            @unlink($temporaryPath);
        }
    }

    private function importFile(
        string $path,
        int $sourceFileId,
        int $samplingPointId,
        string $expectedSamplingPoint,
        IngestionContext $context,
        array &$runStats,
        array &$fileStats,
    ): FileImportResult {
        $batch = [];
        $rowIndex = 0;
        $rowsSeen = 0;
        $rowsStored = 0;
        $rowsRejected = 0;
        $batchRejected = 0;

        foreach ($this->parquetReader->readRows($path) as $row) {
            $record = $this->normalizer->normalize(
                $row,
                $rowIndex++,
                $samplingPointId,
                $expectedSamplingPoint,
                $context,
            );
            $batch[] = $record;
            $rowsSeen++;
            $fileStats['rows_seen']++;

            if (! $record->qualityEligible) {
                $rowsRejected++;
                $batchRejected++;
            }

            if (count($batch) >= self::BATCH_SIZE) {
                $this->measurementRepository->upsertSourceFileRows($sourceFileId, $batch);
                $this->addRowsToRun($runStats, count($batch), $batchRejected);
                $rowsStored += count($batch);
                $fileStats['rows_stored'] += count($batch);
                $fileStats['rows_rejected'] += $batchRejected;
                $batch = [];
                $batchRejected = 0;
            }
        }

        if ($batch !== []) {
            $this->measurementRepository->upsertSourceFileRows($sourceFileId, $batch);
            $this->addRowsToRun($runStats, count($batch), $batchRejected);
            $rowsStored += count($batch);
            $fileStats['rows_stored'] += count($batch);
            $fileStats['rows_rejected'] += $batchRejected;
        }

        return new FileImportResult($rowsSeen, $rowsStored, $rowsRejected);
    }

    private function addRowsToRun(array &$stats, int $stored, int $rejected): void
    {
        $stats['rows_seen'] += $stored;
        $stats['rows_stored'] += $stored;
        $stats['rows_rejected'] += $rejected;
    }

    private function verifyArchive(string $archiveUri, string $expectedHash, int|false $expectedSize): bool
    {
        if ($expectedSize === false || Storage::disk('local')->size($archiveUri) !== $expectedSize) {
            return false;
        }

        $stream = Storage::disk('local')->readStream($archiveUri);

        if (! is_resource($stream)) {
            return false;
        }

        $context = hash_init('sha256');

        try {
            hash_update_stream($context, $stream);
        } finally {
            fclose($stream);
        }

        return hash_final($context) === $expectedHash;
    }

    private function finishRun(int $runId, array $stats, string $status): void
    {
        $this->ingestionRepository->finishRun($runId, $status, $this->result($runId, $stats));
    }

    private function result(int $runId, array $stats): SyncResult
    {
        return new SyncResult(
            $runId,
            $stats['cities_checked'],
            $stats['files_discovered'],
            $stats['files_downloaded'],
            $stats['files_unchanged'],
            $stats['rows_seen'],
            $stats['rows_stored'],
            $stats['rows_rejected'],
            $stats['errors'],
        );
    }
}
