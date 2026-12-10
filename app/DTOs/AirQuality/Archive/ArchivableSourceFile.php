<?php

namespace App\DTOs\AirQuality\Archive;

final readonly class ArchivableSourceFile
{
    public function __construct(
        public int $id,
        public string $datasetCode,
        public string $filename,
        public ?string $sourceUrl,
        public string $localArchiveUri,
        public string $sha256,
        public int $fileSizeBytes,
        public int $oldMeasurementCount = 0,
        public ?string $remoteArchiveUri = null,
    ) {}
}
