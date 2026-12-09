<?php

namespace App\Repositories\Contracts;

use App\DTOs\AirQuality\Archive\ArchivableSourceFile;

interface ArchiveRepository
{
    public function startRun(string $cutoffDate): int;

    /** @return list<ArchivableSourceFile> */
    public function getEligibleSourceFiles(string $cutoffDate, int $afterId, int $limit): array;

    public function markSourceFileArchived(int $sourceFileId, string $remoteArchiveUri): void;

    public function markSourceFileArchiveFailed(int $sourceFileId, string $error): void;

    /** @param list<string> $errors */
    public function finishRun(
        int $runId,
        string $status,
        int $filesConsidered,
        int $filesArchived,
        int $filesFailed,
        int $bytesArchived,
        array $errors,
    ): void;
}
