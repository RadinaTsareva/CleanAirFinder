<?php

namespace App\Repositories\Eloquent;

use App\DTOs\AirQuality\Eea\CityAlias;
use App\DTOs\AirQuality\Eea\IngestionContext;
use App\DTOs\AirQuality\Eea\StoredSourceFile;
use App\DTOs\AirQuality\Eea\SourceFileRestoreContext;
use App\DTOs\AirQuality\Eea\SyncResult;
use App\Repositories\Contracts\EeaIngestionRepository;
use Illuminate\Support\Facades\DB;

final class EloquentEeaIngestionRepository implements EeaIngestionRepository
{
    public function getContext(string $datasetCode): ?IngestionContext
    {
        $source = DB::table('air_quality_sources')->where('code', 'eea')->first();

        if (! $source) {
            return null;
        }

        $dataset = DB::table('air_quality_datasets')
            ->where('source_id', $source->id)
            ->where('code', $datasetCode)
            ->first();

        if (! $dataset || ! $dataset->external_dataset_id) {
            return null;
        }

        $pollutant = DB::table('dataset_pollutants')
            ->join('pollutants', 'dataset_pollutants.pollutant_id', '=', 'pollutants.id')
            ->where('dataset_pollutants.dataset_id', $dataset->id)
            ->where('dataset_pollutants.request_code', 'PM2.5')
            ->first([
                'pollutants.id as pollutant_id',
                'pollutants.preferred_unit',
                'dataset_pollutants.external_code',
            ]);

        if (! $pollutant) {
            return null;
        }

        $cities = DB::table('source_city_names')
            ->where('source_id', $source->id)
            ->orderBy('external_name')
            ->get(['city_id', 'external_name'])
            ->map(fn (object $city) => new CityAlias((int) $city->city_id, $city->external_name))
            ->all();

        if ($cities === []) {
            return null;
        }

        return new IngestionContext(
            (int) $source->id,
            (int) $dataset->id,
            $dataset->code,
            (int) $dataset->external_dataset_id,
            (int) $pollutant->pollutant_id,
            $pollutant->external_code,
            $pollutant->preferred_unit,
            $cities,
        );
    }

    public function getRestoreContextForSourceFile(int $sourceFileId): ?SourceFileRestoreContext
    {
        $file = DB::table('source_files')
            ->join('air_quality_datasets', 'air_quality_datasets.id', '=', 'source_files.dataset_id')
            ->join('air_quality_sources', 'air_quality_sources.id', '=', 'air_quality_datasets.source_id')
            ->where('source_files.id', $sourceFileId)
            ->where('air_quality_sources.code', 'eea')
            ->first([
                'air_quality_sources.id as source_id',
                'air_quality_datasets.code as dataset_code',
                'source_files.filename',
                'source_files.rows_seen',
            ]);

        if (! $file) {
            return null;
        }

        $context = $this->getContext($file->dataset_code);

        if (! $context) {
            return null;
        }

        $expectedSamplingPoint = pathinfo($file->filename, PATHINFO_FILENAME);
        $samplingPointCodes = [
            explode('_', $expectedSamplingPoint, 2)[0],
            $expectedSamplingPoint,
        ];
        $samplingPointId = DB::table('sampling_points')
            ->where('source_id', $file->source_id)
            ->whereIn('external_id', $samplingPointCodes)
            ->orderByRaw('CASE WHEN external_id = ? THEN 0 ELSE 1 END', [$samplingPointCodes[0]])
            ->value('id');

        if ($samplingPointId === null) {
            return null;
        }

        return new SourceFileRestoreContext(
            $context,
            (int) $samplingPointId,
            $expectedSamplingPoint,
            (int) $file->rows_seen,
        );
    }

    public function startRun(int $sourceId, int $datasetId): int
    {
        return (int) DB::table('ingestion_runs')->insertGetId([
            'source_id' => $sourceId,
            'dataset_id' => $datasetId,
            'status' => 'running',
            'started_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function finishRun(int $runId, string $status, SyncResult $result): void
    {
        DB::table('ingestion_runs')->where('id', $runId)->update([
            'status' => $status,
            'files_seen' => $result->filesDiscovered,
            'rows_seen' => $result->rowsSeen,
            'rows_stored' => $result->rowsStored,
            'rows_rejected' => $result->rowsRejected,
            'finished_at' => now(),
            'error_summary' => $result->errors === [] ? null : json_encode(array_slice($result->errors, 0, 20), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'details' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'updated_at' => now(),
        ]);
    }

    public function upsertSamplingPoint(int $sourceId, int $cityId, string $externalId): int
    {
        $stationId = null;

        if (preg_match('/^SPO-([^_]+)/', $externalId, $matches) === 1) {
            $stationId = DB::table('air_quality_stations')
                ->where('source_id', $sourceId)
                ->where('eoi_code', $matches[1])
                ->value('id');
        }

        $row = [
            'source_id' => $sourceId,
            'city_id' => $cityId,
            'external_id' => $externalId,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        $updateColumns = ['city_id', 'updated_at'];

        if ($stationId !== null) {
            $row['station_id'] = $stationId;
            $updateColumns[] = 'station_id';
        }

        DB::table('sampling_points')->upsert(
            [$row],
            ['source_id', 'external_id'],
            $updateColumns,
        );

        return (int) DB::table('sampling_points')
            ->where('source_id', $sourceId)
            ->where('external_id', $externalId)
            ->value('id');
    }

    public function findLatestFile(int $datasetId, string $filename): ?StoredSourceFile
    {
        $file = DB::table('source_files')
            ->where('dataset_id', $datasetId)
            ->where('filename', $filename)
            ->orderByDesc('id')
            ->first(['id', 'sha256', 'remote_etag', 'archive_uri', 'status']);

        return $file ? $this->toStoredSourceFile($file) : null;
    }

    public function findFileByHash(int $datasetId, string $sha256): ?StoredSourceFile
    {
        $file = DB::table('source_files')
            ->where('dataset_id', $datasetId)
            ->where('sha256', $sha256)
            ->first(['id', 'sha256', 'remote_etag', 'archive_uri', 'status']);

        return $file ? $this->toStoredSourceFile($file) : null;
    }

    public function recordDownloadedFile(
        int $runId,
        int $datasetId,
        string $filename,
        string $url,
        string $sha256,
        ?string $etag,
        ?string $lastModified,
        int $size,
        string $archiveUri,
    ): StoredSourceFile {
        $id = (int) DB::table('source_files')->insertGetId([
            'ingestion_run_id' => $runId,
            'dataset_id' => $datasetId,
            'filename' => $filename,
            'source_url' => $url,
            'sha256' => $sha256,
            'remote_etag' => $etag,
            'remote_last_modified' => $lastModified,
            'file_size_bytes' => $size,
            'archive_uri' => $archiveUri,
            'status' => 'downloaded',
            'downloaded_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return new StoredSourceFile($id, $sha256, $etag, $archiveUri, 'downloaded');
    }

    public function updateFileImportState(
        int $sourceFileId,
        string $status,
        int $rowsSeen,
        int $rowsStored,
        int $rowsRejected,
        ?string $errorSummary = null,
    ): void {
        DB::table('source_files')->where('id', $sourceFileId)->update([
            'status' => $status,
            'rows_seen' => $rowsSeen,
            'rows_stored' => $rowsStored,
            'rows_rejected' => $rowsRejected,
            'error_summary' => $errorSummary,
            'updated_at' => now(),
        ]);
    }

    private function toStoredSourceFile(object $file): StoredSourceFile
    {
        return new StoredSourceFile(
            (int) $file->id,
            $file->sha256,
            $file->remote_etag,
            $file->archive_uri,
            $file->status,
        );
    }
}
