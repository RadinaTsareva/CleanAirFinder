<?php

namespace App\DTOs\AirQuality\Eea;

final readonly class FileImportResult
{
    public function __construct(
        public int $rowsSeen,
        public int $rowsStored,
        public int $rowsRejected,
    ) {}
}
