<?php

namespace App\Repositories\Eloquent;

use App\DTOs\AirQuality\Archive\ArchivableSourceFile;
use App\Repositories\Contracts\ArchiveRepository;
use Illuminate\Support\Facades\DB;

final class EloquentArchiveRepository implements ArchiveRepository
{
    public function startRun(string $cutoffDate): int
    {
        return (int) DB::table('archive_runs')->insertGetId([
            'status' => 'running',
            'cutoff_date' => $cutoffDate,
            'started_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function getEligibleSourceFiles(string $cutoffDate, int $afterId, int $limit): array
    {
        return DB::table('source_files')
            ->join('air_quality_datasets', 'air_quality_datasets.id', '=', 'source_files.dataset_id')
            ->join('measurements', 'measurements.source_file_id', '=', 'source_files.id')
            ->where('source_files.id', '>', $afterId)
            ->where('source_files.status', 'processed')
            ->whereNotNull('source_files.archive_uri')
            ->whereNotNull('source_files.sha256')
            ->whereNotNull('source_files.file_size_bytes')
            ->groupBy(
                'source_files.id',
                'air_quality_datasets.code',
                'source_files.filename',
                'source_files.source_url',
                'source_files.archive_uri',
                'source_files.remote_archive_uri',
                'source_files.sha256',
                'source_files.file_size_bytes',
            )
            ->havingRaw('COUNT(measurements.id) > 0')
            ->havingRaw(
                'SUM(CASE WHEN measurements.measurement_date < ? THEN 1 ELSE 0 END) > 0',
                [$cutoffDate],
            )
            ->orderBy('source_files.id')
            ->limit($limit)
            ->select([
                'source_files.id',
                'air_quality_datasets.code as dataset_code',
                'source_files.filename',
                'source_files.source_url',
                'source_files.archive_uri as local_archive_uri',
                'source_files.remote_archive_uri',
                'source_files.sha256',
                'source_files.file_size_bytes',
            ])
            ->selectRaw(
                'SUM(CASE WHEN measurements.measurement_date < ? THEN 1 ELSE 0 END) as old_measurement_count',
                [$cutoffDate],
            )
            ->get()
            ->map(fn (object $file) => new ArchivableSourceFile(
                (int) $file->id,
                $file->dataset_code,
                $file->filename,
                $file->source_url,
                $file->local_archive_uri,
                $file->sha256,
                (int) $file->file_size_bytes,
                (int) $file->old_measurement_count,
                $file->remote_archive_uri,
            ))
            ->all();
    }

    public function markSourceFileArchived(int $sourceFileId, string $remoteArchiveUri): void
    {
        DB::table('source_files')->where('id', $sourceFileId)->update([
            'archive_status' => 'archived',
            'remote_archive_uri' => $remoteArchiveUri,
            'archive_verified_at' => now(),
            'archive_attempts' => DB::raw('archive_attempts + 1'),
            'archive_error' => null,
            'updated_at' => now(),
        ]);
    }

    public function markSourceFileArchiveFailed(int $sourceFileId, string $error): void
    {
        DB::table('source_files')->where('id', $sourceFileId)->update([
            'archive_status' => 'failed',
            'archive_attempts' => DB::raw('archive_attempts + 1'),
            'archive_error' => mb_substr($error, 0, 10000),
            'updated_at' => now(),
        ]);
    }

    public function getArchivedSourceFile(int $sourceFileId): ?ArchivableSourceFile
    {
        $file = DB::table('source_files')
            ->join('air_quality_datasets', 'air_quality_datasets.id', '=', 'source_files.dataset_id')
            ->where('source_files.id', $sourceFileId)
            ->where('source_files.status', 'processed')
            ->where('source_files.archive_status', 'archived')
            ->whereNotNull('source_files.archive_verified_at')
            ->whereNotNull('source_files.remote_archive_uri')
            ->whereNotNull('source_files.sha256')
            ->whereNotNull('source_files.file_size_bytes')
            ->first([
                'source_files.id',
                'air_quality_datasets.code as dataset_code',
                'source_files.filename',
                'source_files.source_url',
                'source_files.remote_archive_uri as archive_uri',
                'source_files.sha256',
                'source_files.file_size_bytes',
            ]);

        return $file ? new ArchivableSourceFile(
            (int) $file->id,
            $file->dataset_code,
            $file->filename,
            $file->source_url,
            $file->archive_uri,
            $file->sha256,
            (int) $file->file_size_bytes,
            0,
            $file->archive_uri,
        ) : null;
    }

    public function purgeOldMeasurements(int $sourceFileId, string $cutoffDate): int
    {
        return DB::transaction(function () use ($sourceFileId, $cutoffDate): int {
            $sourceFile = DB::table('source_files')
                ->where('id', $sourceFileId)
                ->lockForUpdate()
                ->first(['archive_status', 'archive_verified_at', 'remote_archive_uri', 'measurements_purged_count']);

            if (! $sourceFile
                || $sourceFile->archive_status !== 'archived'
                || $sourceFile->archive_verified_at === null
                || $sourceFile->remote_archive_uri === null) {
                throw new \RuntimeException('Measurements cannot be purged before the archive object is verified.');
            }

            $deleted = DB::table('measurements')
                ->where('source_file_id', $sourceFileId)
                ->whereNotNull('measurement_date')
                ->where('measurement_date', '<', $cutoffDate)
                ->delete();

            if ($deleted > 0) {
                $hasRemainingMeasurements = DB::table('measurements')
                    ->where('source_file_id', $sourceFileId)
                    ->exists();

                DB::table('source_files')->where('id', $sourceFileId)->update([
                    'measurements_available' => $hasRemainingMeasurements,
                    'measurements_purged_at' => now(),
                    'measurements_purged_before' => $cutoffDate,
                    'measurements_purged_count' => (int) $sourceFile->measurements_purged_count + $deleted,
                    'measurements_restored_at' => null,
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('source_files')->where('id', $sourceFileId)->update([
                    'measurements_available' => DB::table('measurements')
                        ->where('source_file_id', $sourceFileId)
                        ->exists(),
                    'updated_at' => now(),
                ]);
            }

            return $deleted;
        });
    }

    public function markMeasurementsRestored(int $sourceFileId): void
    {
        DB::table('source_files')
            ->where('id', $sourceFileId)
            ->where('archive_status', 'archived')
            ->whereNotNull('archive_verified_at')
            ->update([
                'measurements_available' => true,
                'measurements_restored_at' => now(),
                'updated_at' => now(),
            ]);
    }

    public function finishRun(
        int $runId,
        string $status,
        int $filesConsidered,
        int $filesArchived,
        int $filesFailed,
        int $bytesArchived,
        int $measurementRowsDeleted,
        array $errors,
    ): void {
        DB::table('archive_runs')->where('id', $runId)->update([
            'status' => $status,
            'files_considered' => $filesConsidered,
            'files_archived' => $filesArchived,
            'files_failed' => $filesFailed,
            'bytes_archived' => $bytesArchived,
            'measurement_rows_deleted' => $measurementRowsDeleted,
            'details' => json_encode(['errors' => array_slice($errors, 0, 20)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'error_summary' => $errors === [] ? null : mb_substr(implode("\n", array_slice($errors, 0, 20)), 0, 10000),
            'finished_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
