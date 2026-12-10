<?php

namespace App\Console\Commands;

use App\Services\AirQuality\Archive\RestoreArchivedEeaMeasurementsService;
use Illuminate\Console\Command;
use RuntimeException;

final class RestoreArchivedEeaMeasurements extends Command
{
    protected $signature = 'air-quality:restore-eea {sourceFileId : The archived EEA source file record ID}';

    protected $description = 'Restore EEA measurement rows from a verified bucket archive';

    public function handle(RestoreArchivedEeaMeasurementsService $restoreService): int
    {
        try {
            $rowsRestored = $restoreService->restore((int) $this->argument('sourceFileId'));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Restored {$rowsRestored} EEA measurement row(s) from the bucket archive.");

        return self::SUCCESS;
    }
}
