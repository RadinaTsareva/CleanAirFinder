<?php

namespace App\DTOs\AirQuality\Eea;

final readonly class StoredSourceFile
{
    public function __construct(
        public int $id,
        public string $sha256,
        public ?string $etag,
        public string $archiveUri,
        public string $status,
    ) {}
}
