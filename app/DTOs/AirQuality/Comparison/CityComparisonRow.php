<?php

namespace App\DTOs\AirQuality\Comparison;

final readonly class CityComparisonRow
{
    /** @param list<CityComparisonResult> $scenarioResults */
    public function __construct(
        public int $cityId,
        public string $cityName,
        public array $scenarioResults,
    ) {}
}
