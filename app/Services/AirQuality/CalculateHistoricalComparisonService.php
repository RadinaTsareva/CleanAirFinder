<?php

namespace App\Services\AirQuality;

use App\DTOs\AirQuality\CityReference;
use App\DTOs\AirQuality\Comparison\AirQualityComparison;
use App\DTOs\AirQuality\Comparison\CityComparisonResult;
use App\DTOs\AirQuality\Comparison\CityComparisonRow;
use App\DTOs\AirQuality\Comparison\ComparisonPeriod;
use App\DTOs\AirQuality\Comparison\ScenarioComparison;
use App\DTOs\AirQuality\Comparison\StationSelectionScenario;
use App\DTOs\AirQuality\StationDailyValue;
use App\Repositories\Contracts\CityRepository;
use App\Repositories\Contracts\MeasurementRepository;
use DateTimeImmutable;

final class CalculateHistoricalComparisonService
{
    private const MINIMUM_COVERAGE_PERCENT = 75.0;

    public function __construct(
        private readonly CityRepository $cities,
        private readonly MeasurementRepository $measurements,
    ) {}

    public function calculate(DateTimeImmutable $from, DateTimeImmutable $to): AirQualityComparison
    {
        $period = new ComparisonPeriod($from, $to);
        $cities = $this->cities->getBulgarianCities();
        $dailyStationValues = $this->preferE1aForMatchingStationDay(
            $this->measurements->getStationDailyValues($from, $to),
        );
        $scenarios = [];
        $resultsByCity = [];

        foreach (StationSelectionScenario::cases() as $scenario) {
            $valuesByCityAndDay = [];

            foreach ($dailyStationValues as $reading) {
                if (! $scenario->includes($reading->stationArea)) {
                    continue;
                }

                $valuesByCityAndDay[$reading->cityId][$reading->date][$reading->observationUnitId] = $reading;
            }

            $cityResults = [];

            foreach ($cities as $city) {
                $dailyCityValues = [];
                $usesOperationalE2a = false;

                foreach ($valuesByCityAndDay[$city->id] ?? [] as $stationValues) {
                    $dailyCityValues[] = array_sum(array_map(
                        static fn ($reading): float => $reading->value,
                        $stationValues,
                    )) / count($stationValues);

                    foreach ($stationValues as $reading) {
                        $usesOperationalE2a = $usesOperationalE2a || $reading->datasetCode === 'e2a';
                    }
                }

                $observedDays = count($dailyCityValues);
                $coveragePercent = $period->expectedDays() === 0
                    ? 0.0
                    : ($observedDays / $period->expectedDays()) * 100;
                $eligible = $coveragePercent >= self::MINIMUM_COVERAGE_PERCENT;
                $average = $eligible && $observedDays > 0
                    ? array_sum($dailyCityValues) / $observedDays
                    : null;

                $cityResults[] = new CityComparisonResult(
                    cityId: $city->id,
                    cityName: $city->name,
                    average: $average,
                    observedDays: $observedDays,
                    expectedDays: $period->expectedDays(),
                    coveragePercent: $coveragePercent,
                    eligible: $eligible,
                    usesOperationalE2a: $usesOperationalE2a,
                );
            }

            $eligibleCities = array_values(array_filter(
                $cityResults,
                static fn (CityComparisonResult $result): bool => $result->eligible && $result->average !== null,
            ));

            $winners = [];

            if ($eligibleCities !== []) {
                $lowestAverage = min(array_map(
                    static fn (CityComparisonResult $result): float => $result->average,
                    $eligibleCities,
                ));
                $winners = array_values(array_filter(
                    $eligibleCities,
                    static fn (CityComparisonResult $result): bool => $result->average === $lowestAverage,
                ));
            }

            $scenarios[] = new ScenarioComparison($scenario, $cityResults, $winners);

            foreach ($cityResults as $cityResult) {
                $resultsByCity[$cityResult->cityId][] = $cityResult;
            }
        }

        $cityRows = array_map(
            static fn (CityReference $city): CityComparisonRow => new CityComparisonRow(
                cityId: $city->id,
                cityName: $city->name,
                scenarioResults: $resultsByCity[$city->id] ?? [],
            ),
            $cities,
        );

        return new AirQualityComparison($period, $scenarios, $cityRows);
    }

    /** @param list<StationDailyValue> $readings
     * @return list<StationDailyValue>
     */
    private function preferE1aForMatchingStationDay(array $readings): array
    {
        $selected = [];

        foreach (['e1a', 'e2a'] as $datasetCode) {
            foreach ($readings as $reading) {
                if ($reading->datasetCode !== $datasetCode) {
                    continue;
                }

                $key = $reading->observationUnitId.'|'.$reading->date;
                $selected[$key] ??= $reading;
            }
        }

        return array_values($selected);
    }
}
