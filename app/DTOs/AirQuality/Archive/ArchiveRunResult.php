<?php

namespace App\DTOs\AirQuality\Archive;

final readonly class ArchiveRunResult
{
    /** @param list<string> $errors */
    public function __construct(
        public int $runId,
        public string $cutoffDate,
        public bool $dryRun,
        public int $filesConsidered,
        public int $filesArchived,
        public int $filesFailed,
        public int $bytesArchived,
        public int $measurementRowsDeleted,
        public array $errors,
    ) {}
}
