<?php

namespace App\DTOs\AirQuality\Comparison;

final readonly class ScenarioComparison
{
    /**
     * @param  list<CityComparisonResult>  $cities
     * @param  list<CityComparisonResult>  $winners
     */
    public function __construct(
        public StationSelectionScenario $scenario,
        public array $cities,
        public array $winners,
    ) {}
}
