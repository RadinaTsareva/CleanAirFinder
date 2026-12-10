<?php

namespace App\DTOs\AirQuality\Comparison;

final readonly class CityComparisonResult
{
    public function __construct(
        public int $cityId,
        public string $cityName,
        public ?float $average,
        public int $observedDays,
        public int $expectedDays,
        public float $coveragePercent,
        public bool $eligible,
        public bool $usesOperationalE2a,
    ) {}

    public function hasData(): bool
    {
        return $this->observedDays > 0;
    }
}
