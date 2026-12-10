<?php

namespace App\Repositories\Contracts;

use App\DTOs\AirQuality\Eea\IngestionContext;
use App\DTOs\AirQuality\Eea\StoredSourceFile;
use App\DTOs\AirQuality\Eea\SyncResult;
use App\DTOs\AirQuality\Eea\SourceFileRestoreContext;

interface EeaIngestionRepository
{
    public function getContext(string $datasetCode): ?IngestionContext;

    public function getRestoreContextForSourceFile(int $sourceFileId): ?SourceFileRestoreContext;

    public function startRun(int $sourceId, int $datasetId): int;

    public function finishRun(int $runId, string $status, SyncResult $result): void;

    public function upsertSamplingPoint(int $sourceId, int $cityId, string $externalId): int;

    public function findLatestFile(int $datasetId, string $filename): ?StoredSourceFile;

    public function findFileByHash(int $datasetId, string $sha256): ?StoredSourceFile;

    public function recordDownloadedFile(
        int $runId,
        int $datasetId,
        string $filename,
        string $url,
        string $sha256,
        ?string $etag,
        ?string $lastModified,
        int $size,
        string $archiveUri,
    ): StoredSourceFile;

    public function updateFileImportState(
        int $sourceFileId,
        string $status,
        int $rowsSeen,
        int $rowsStored,
        int $rowsRejected,
        ?string $errorSummary = null,
    ): void;
}
