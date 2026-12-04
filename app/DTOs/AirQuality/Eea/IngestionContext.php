<?php

namespace App\DTOs\AirQuality\Eea;

final readonly class IngestionContext
{
    /** @param list<CityAlias> $cities */
    public function __construct(
        public int $sourceId,
        public int $datasetId,
        public string $datasetCode,
        public int $externalDatasetId,
        public int $pollutantId,
        public string $externalPollutantCode,
        public string $preferredUnit,
        public array $cities,
    ) {}
}
