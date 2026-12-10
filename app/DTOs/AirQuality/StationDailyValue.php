<?php

namespace App\DTOs\AirQuality;

final readonly class StationDailyValue
{
    public function __construct(
        public int $cityId,
        public int $observationUnitId,
        public ?string $stationArea,
        public string $date,
        public float $value,
        public string $datasetCode = 'e1a',
    ) {}
}
