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
            ->where('source_files.archive_status', '!=', 'archived')
            ->whereNull('source_files.remote_archive_uri')
            ->whereNotNull('source_files.archive_uri')
            ->whereNotNull('source_files.sha256')
            ->whereNotNull('source_files.file_size_bytes')
            ->groupBy(
                'source_files.id',
                'air_quality_datasets.code',
                'source_files.filename',
                'source_files.source_url',
                'source_files.archive_uri',
                'source_files.sha256',
                'source_files.file_size_bytes',
            )
            ->havingRaw('COUNT(measurements.id) > 0')
            ->havingRaw('COUNT(measurements.measurement_date) = COUNT(measurements.id)')
            ->havingRaw('MAX(measurements.measurement_date) < ?', [$cutoffDate])
            ->orderBy('source_files.id')
            ->limit($limit)
            ->get([
                'source_files.id',
                'air_quality_datasets.code as dataset_code',
                'source_files.filename',
                'source_files.source_url',
                'source_files.archive_uri as local_archive_uri',
                'source_files.sha256',
                'source_files.file_size_bytes',
            ])
            ->map(fn (object $file) => new ArchivableSourceFile(
                (int) $file->id,
                $file->dataset_code,
                $file->filename,
                $file->source_url,
                $file->local_archive_uri,
                $file->sha256,
                (int) $file->file_size_bytes,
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

    public function finishRun(
        int $runId,
        string $status,
        int $filesConsidered,
        int $filesArchived,
        int $filesFailed,
        int $bytesArchived,
        array $errors,
    ): void {
        DB::table('archive_runs')->where('id', $runId)->update([
            'status' => $status,
            'files_considered' => $filesConsidered,
            'files_archived' => $filesArchived,
            'files_failed' => $filesFailed,
            'bytes_archived' => $bytesArchived,
            'details' => json_encode(['errors' => array_slice($errors, 0, 20)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'error_summary' => $errors === [] ? null : mb_substr(implode("\n", array_slice($errors, 0, 20)), 0, 10000),
            'finished_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
