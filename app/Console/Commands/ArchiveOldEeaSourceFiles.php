<?php

namespace App\Console\Commands;

use App\Services\AirQuality\Archive\ArchiveOldEeaSourceFilesService;
use Illuminate\Console\Command;
use RuntimeException;

final class ArchiveOldEeaSourceFiles extends Command
{
    protected $signature = 'air-quality:archive-eea {--execute : Archive and verify source files, then purge older database rows}';

    protected $description = 'Archive old EEA Parquet files and purge measurements older than the retention window';

    public function handle(ArchiveOldEeaSourceFilesService $archiveService): int
    {
        try {
            $result = $archiveService->run((bool) $this->option('execute'));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Archive run {$result->runId}; cutoff date: {$result->cutoffDate}.");

        if ($result->dryRun) {
            $this->line("Dry run: {$result->filesConsidered} eligible source file(s) would be copied.");
        } else {
            $this->line("Archived: {$result->filesArchived}; failed: {$result->filesFailed}; measurement rows deleted: {$result->measurementRowsDeleted}; bytes: {$result->bytesArchived}.");
        }

        return $result->filesFailed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
