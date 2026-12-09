<?php

namespace App\Console\Commands;

use App\Services\AirQuality\Archive\ArchiveOldEeaSourceFilesService;
use Illuminate\Console\Command;
use RuntimeException;

final class ArchiveOldEeaSourceFiles extends Command
{
    protected $signature = 'air-quality:archive-eea {--execute : Copy eligible source files to the configured archive disk}';

    protected $description = 'Find or archive processed EEA Parquet files older than the retention window';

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
            $this->line("Archived: {$result->filesArchived}; failed: {$result->filesFailed}; bytes: {$result->bytesArchived}.");
        }

        return $result->filesFailed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
