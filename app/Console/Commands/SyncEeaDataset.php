<?php

namespace App\Console\Commands;

use App\Services\AirQuality\Eea\SyncEeaAirQualityService;
use Illuminate\Console\Command;
use Throwable;

final class SyncEeaDataset extends Command
{
    protected $signature = 'air-quality:sync-eea {dataset=e1a}';

    protected $description = 'Discover, archive, validate, and import EEA PM2.5 Parquet files';

    public function handle(SyncEeaAirQualityService $service): int
    {
        $datasetCode = strtolower((string) $this->argument('dataset'));

        if (! in_array($datasetCode, ['e1a', 'e2a'], true)) {
            $this->error('Dataset must be e1a or e2a.');

            return self::FAILURE;
        }

        try {
            $result = $service->sync($datasetCode);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'EEA %s sync %d: checked %d cities, found %d files, downloaded %d new files, unchanged %d, rows seen %d, stored %d, quality-excluded %d, errors %d.',
            strtoupper($datasetCode),
            $result->runId,
            $result->citiesChecked,
            $result->filesDiscovered,
            $result->filesDownloaded,
            $result->filesUnchanged,
            $result->rowsSeen,
            $result->rowsStored,
            $result->rowsRejected,
            count($result->errors),
        ));

        foreach ($result->errors as $error) {
            $this->warn($error);
        }

        return $result->succeeded() ? self::SUCCESS : self::FAILURE;
    }
}
