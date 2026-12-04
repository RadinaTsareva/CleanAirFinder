<?php

namespace App\Jobs;

use App\Services\AirQuality\Eea\SyncEeaAirQualityService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

final class SyncEeaDatasetJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 1800;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public readonly string $datasetCode) {}

    public function handle(SyncEeaAirQualityService $service): void
    {
        $result = $service->sync($this->datasetCode);

        Log::info('EEA air-quality dataset ingestion completed.', [
            'dataset' => $this->datasetCode,
            'run_id' => $result->runId,
            'cities_checked' => $result->citiesChecked,
            'files_discovered' => $result->filesDiscovered,
            'files_downloaded' => $result->filesDownloaded,
            'files_unchanged' => $result->filesUnchanged,
            'rows_seen' => $result->rowsSeen,
            'rows_stored' => $result->rowsStored,
            'rows_quality_excluded' => $result->rowsRejected,
            'errors' => $result->errors,
        ]);
    }
}
