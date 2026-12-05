<?php

namespace App\DTOs\AirQuality\Comparison;

final readonly class AirQualityComparison
{
    /**
     * @param  list<ScenarioComparison>  $scenarios
     * @param  list<CityComparisonRow>  $cityRows
     */
    public function __construct(
        public ComparisonPeriod $period,
        public array $scenarios,
        public array $cityRows,
    ) {}
}
