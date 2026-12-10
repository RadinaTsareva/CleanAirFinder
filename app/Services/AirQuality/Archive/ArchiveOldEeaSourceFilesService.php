<?php

namespace App\Services\AirQuality\Archive;

use App\DTOs\AirQuality\Archive\ArchiveRunResult;
use App\Providers\AirQuality\Contracts\EeaAirQualityProvider;
use App\Providers\Archive\Contracts\ArchiveObjectStorage;
use App\Repositories\Contracts\ArchiveRepository;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class ArchiveOldEeaSourceFilesService
{
    public function __construct(
        private readonly ArchiveRepository $archiveRepository,
        private readonly EeaAirQualityProvider $eeaProvider,
        private readonly ArchiveObjectStorage $objectStorage,
    ) {}

    public function run(bool $execute): ArchiveRunResult
    {
        if ($execute && ! config('air_quality_archive.enabled')) {
            throw new RuntimeException('Archiving is disabled. Set AIR_QUALITY_ARCHIVE_ENABLED=true before executing.');
        }

        $retentionMonths = (int) config('air_quality_archive.retention_months', 36);

        if ($retentionMonths < 1) {
            throw new RuntimeException('Archive retention must be at least one month.');
        }

        $cutoffDate = now('Europe/Sofia')->subMonthsNoOverflow($retentionMonths)->toDateString();
        $runId = $this->archiveRepository->startRun($cutoffDate);
        $filesConsidered = 0;
        $filesArchived = 0;
        $filesFailed = 0;
        $bytesArchived = 0;
        $measurementRowsDeleted = 0;
        $errors = [];
        $lastId = 0;
        $batchSize = max(1, (int) config('air_quality_archive.batch_size', 100));

        try {
            do {
                $files = $this->archiveRepository->getEligibleSourceFiles($cutoffDate, $lastId, $batchSize);

                foreach ($files as $file) {
                    $lastId = $file->id;
                    $filesConsidered++;

                    if (! $execute) {
                        continue;
                    }

                    try {
                        $temporaryPath = null;
                        $sourcePath = Storage::disk('local')->path($file->localArchiveUri);

                        try {
                            if (! is_file($sourcePath)) {
                                if ($file->sourceUrl === null) {
                                    throw new RuntimeException('The local Parquet file and its EEA download URL are both unavailable.');
                                }

                                $temporaryPath = tempnam(sys_get_temp_dir(), 'eea-archive-');

                                if ($temporaryPath === false) {
                                    throw new RuntimeException('Could not create a temporary file for the EEA download.');
                                }

                                $this->eeaProvider->downloadTo($file->sourceUrl, $temporaryPath);
                                $sourcePath = $temporaryPath;
                            }

                            $this->objectStorage->copyAndVerify($file, $sourcePath);
                        } finally {
                            if ($temporaryPath !== null) {
                                @unlink($temporaryPath);
                            }
                        }

                        $this->archiveRepository->markSourceFileArchived(
                            $file->id,
                            $file->remoteArchiveUri ?? $file->localArchiveUri,
                        );
                        $filesArchived++;
                        $bytesArchived += $file->fileSizeBytes;
                    } catch (Throwable $exception) {
                        $this->archiveRepository->markSourceFileArchiveFailed($file->id, $exception->getMessage());
                        $filesFailed++;
                        if (count($errors) < 20) {
                            $errors[] = $file->filename.': '.$exception->getMessage();
                        }
                        Log::warning('EEA source file archive failed.', [
                            'archive_run_id' => $runId,
                            'source_file_id' => $file->id,
                            'dataset' => $file->datasetCode,
                            'filename' => $file->filename,
                            'exception' => $exception->getMessage(),
                        ]);

                        continue;
                    }

                    try {
                        $measurementRowsDeleted += $this->archiveRepository->purgeOldMeasurements(
                            $file->id,
                            $cutoffDate,
                        );
                    } catch (Throwable $exception) {
                        $filesFailed++;
                        if (count($errors) < 20) {
                            $errors[] = $file->filename.' measurement purge: '.$exception->getMessage();
                        }
                        Log::warning('EEA old measurements could not be purged after archival.', [
                            'archive_run_id' => $runId,
                            'source_file_id' => $file->id,
                            'dataset' => $file->datasetCode,
                            'filename' => $file->filename,
                            'exception' => $exception->getMessage(),
                        ]);
                    }
                }
            } while (count($files) === $batchSize);

            $status = ! $execute
                ? 'dry_run'
                : ($filesFailed > 0 ? 'completed_with_errors' : 'completed');

            $this->archiveRepository->finishRun(
                $runId,
                $status,
                $filesConsidered,
                $filesArchived,
                $filesFailed,
                $bytesArchived,
                $measurementRowsDeleted,
                $errors,
            );
        } catch (Throwable $exception) {
            if (count($errors) < 20) {
                $errors[] = $exception->getMessage();
            }
            $this->archiveRepository->finishRun(
                $runId,
                'failed',
                $filesConsidered,
                $filesArchived,
                $filesFailed,
                $bytesArchived,
                $measurementRowsDeleted,
                $errors,
            );

            throw $exception;
        }

        Log::info('EEA source file archive run finished.', [
            'archive_run_id' => $runId,
            'status' => $status,
            'cutoff_date' => $cutoffDate,
            'dry_run' => ! $execute,
            'files_considered' => $filesConsidered,
            'files_archived' => $filesArchived,
            'files_failed' => $filesFailed,
            'bytes_archived' => $bytesArchived,
            'measurement_rows_deleted' => $measurementRowsDeleted,
        ]);

        return new ArchiveRunResult(
            $runId,
            $cutoffDate,
            ! $execute,
            $filesConsidered,
            $filesArchived,
            $filesFailed,
            $bytesArchived,
            $measurementRowsDeleted,
            $errors,
        );
    }
}
