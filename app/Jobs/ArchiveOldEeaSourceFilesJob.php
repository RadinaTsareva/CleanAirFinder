<?php

namespace App\Jobs;

use App\Services\AirQuality\Archive\ArchiveOldEeaSourceFilesService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

final class ArchiveOldEeaSourceFilesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 1800;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(ArchiveOldEeaSourceFilesService $archiveService): void
    {
        $result = $archiveService->run(true);

        if ($result->filesFailed > 0) {
            throw new RuntimeException("{$result->filesFailed} EEA source file(s) could not be archived.");
        }
    }
}
