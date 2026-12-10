<?php

namespace Tests\Unit;

use App\DTOs\AirQuality\CityReference;
use App\DTOs\AirQuality\Comparison\AirQualityComparison;
use App\DTOs\AirQuality\Comparison\CityComparisonResult;
use App\DTOs\AirQuality\Comparison\ScenarioComparison;
use App\DTOs\AirQuality\Comparison\StationSelectionScenario;
use App\DTOs\AirQuality\StationDailyValue;
use App\Repositories\Contracts\CityRepository;
use App\Repositories\Contracts\MeasurementRepository;
use App\Services\AirQuality\CalculateHistoricalComparisonService;
use DateTimeImmutable;
use Mockery;
use Tests\TestCase;

class CalculateHistoricalComparisonServiceTest extends TestCase
{
    public function test_it_selects_a_different_winner_for_each_approved_station_scenario(): void
    {
        $cities = [
            new CityReference(1, 'Варна'),
            new CityReference(2, 'Русе'),
            new CityReference(3, 'София'),
        ];
        $readings = [];

        for ($day = 1; $day <= 4; $day++) {
            $date = sprintf('2025-01-%02d', $day);
            $readings[] = new StationDailyValue(2, 20, 'urban', $date, 10.0);
            $readings[] = new StationDailyValue(3, 30, 'urban', $date, 20.0);

            for ($station = 31; $station <= 35; $station++) {
                $readings[] = new StationDailyValue(3, $station, 'rural-nearcity', $date, 1.0);
            }

            if ($day <= 3) {
                $readings[] = new StationDailyValue(1, 10, null, $date, 5.0);
            }
        }

        $comparison = $this->calculate(
            $cities,
            $readings,
            new DateTimeImmutable('2025-01-01'),
            new DateTimeImmutable('2025-01-04'),
        );

        $urbanOnly = $this->scenario($comparison->scenarios, StationSelectionScenario::UrbanOnly);
        $urbanSuburbanUnknown = $this->scenario($comparison->scenarios, StationSelectionScenario::UrbanSuburbanAndUnknown);
        $allStations = $this->scenario($comparison->scenarios, StationSelectionScenario::AllStations);

        $this->assertSame(['Русе'], array_map(
            static fn (CityComparisonResult $winner): string => $winner->cityName,
            $urbanOnly->winners,
        ));
        $this->assertSame(['Варна'], array_map(
            static fn (CityComparisonResult $winner): string => $winner->cityName,
            $urbanSuburbanUnknown->winners,
        ));
        $this->assertSame(['София'], array_map(
            static fn (CityComparisonResult $winner): string => $winner->cityName,
            $allStations->winners,
        ));

        $varnaUrban = $this->cityResult($urbanOnly->cities, 1);
        $varnaUnknown = $this->cityResult($urbanSuburbanUnknown->cities, 1);
        $sofiaAll = $this->cityResult($allStations->cities, 3);

        $this->assertNull($varnaUrban->average);
        $this->assertFalse($varnaUrban->hasData());
        $this->assertTrue($varnaUnknown->eligible);
        $this->assertSame(75.0, $varnaUnknown->coveragePercent);
        $this->assertSame(5.0, $varnaUnknown->average);
        $this->assertEqualsWithDelta(25 / 6, $sofiaAll->average, 0.000001);
    }

    public function test_it_gives_each_selected_station_and_each_observed_city_day_equal_weight(): void
    {
        $comparison = $this->calculate(
            [new CityReference(1, 'София')],
            [
                new StationDailyValue(1, 11, 'urban', '2025-01-01', 0.0),
                new StationDailyValue(1, 12, 'urban', '2025-01-01', 100.0),
                new StationDailyValue(1, 11, 'urban', '2025-01-02', 100.0),
            ],
            new DateTimeImmutable('2025-01-01'),
            new DateTimeImmutable('2025-01-02'),
        );

        foreach ($comparison->scenarios as $scenario) {
            $this->assertSame(75.0, $scenario->cities[0]->average);
            $this->assertSame(100.0, $scenario->cities[0]->coveragePercent);
        }
    }

    public function test_it_uses_the_full_inclusive_leap_year_period_for_coverage(): void
    {
        $cities = [
            new CityReference(1, 'София'),
            new CityReference(2, 'Русе'),
            new CityReference(3, 'Варна'),
        ];
        $readings = [
            new StationDailyValue(1, 11, 'urban', '2024-02-28', 10.0),
            new StationDailyValue(1, 11, 'urban', '2024-02-29', 10.0),
            new StationDailyValue(1, 11, 'urban', '2024-03-02', 10.0),
            new StationDailyValue(2, 21, 'urban', '2024-02-28', 1.0),
            new StationDailyValue(2, 21, 'urban', '2024-02-29', 1.0),
        ];

        $comparison = $this->calculate(
            $cities,
            $readings,
            new DateTimeImmutable('2024-02-28'),
            new DateTimeImmutable('2024-03-02'),
        );
        $urban = $this->scenario($comparison->scenarios, StationSelectionScenario::UrbanOnly);

        $sofia = $this->cityResult($urban->cities, 1);
        $ruse = $this->cityResult($urban->cities, 2);
        $varna = $this->cityResult($urban->cities, 3);

        $this->assertSame(4, $sofia->expectedDays);
        $this->assertSame(3, $sofia->observedDays);
        $this->assertSame(75.0, $sofia->coveragePercent);
        $this->assertTrue($sofia->eligible);
        $this->assertSame(2, $ruse->observedDays);
        $this->assertSame(50.0, $ruse->coveragePercent);
        $this->assertFalse($ruse->eligible);
        $this->assertNull($ruse->average);
        $this->assertSame(0.0, $varna->coveragePercent);
        $this->assertFalse($varna->hasData());
        $this->assertSame(['София'], array_map(
            static fn (CityComparisonResult $winner): string => $winner->cityName,
            $urban->winners,
        ));
    }

    public function test_it_returns_every_city_tied_for_the_lowest_eligible_average(): void
    {
        $comparison = $this->calculate(
            [new CityReference(1, 'Русе'), new CityReference(2, 'София')],
            [
                new StationDailyValue(1, 11, 'urban', '2025-05-01', 7.5),
                new StationDailyValue(2, 21, 'urban', '2025-05-01', 7.5),
            ],
            new DateTimeImmutable('2025-05-01'),
            new DateTimeImmutable('2025-05-01'),
        );

        foreach ($comparison->scenarios as $scenario) {
            $this->assertSame(['Русе', 'София'], array_map(
                static fn (CityComparisonResult $winner): string => $winner->cityName,
                $scenario->winners,
            ));
        }
    }

    public function test_e1a_takes_precedence_for_the_same_station_and_day_while_e2a_fills_missing_days(): void
    {
        $comparison = $this->calculate(
            [new CityReference(1, 'Русе')],
            [
                new StationDailyValue(1, 11, 'urban', '2025-01-01', 100.0, 'e2a'),
                new StationDailyValue(1, 11, 'urban', '2025-01-01', 10.0, 'e1a'),
                new StationDailyValue(1, 11, 'urban', '2025-01-02', 20.0, 'e2a'),
            ],
            new DateTimeImmutable('2025-01-01'),
            new DateTimeImmutable('2025-01-02'),
        );

        foreach ($comparison->scenarios as $scenario) {
            $city = $scenario->cities[0];

            $this->assertSame(15.0, $city->average);
            $this->assertTrue($city->usesOperationalE2a);
        }
    }

    /** @param list<CityReference> $cities @param list<StationDailyValue> $readings */
    private function calculate(
        array $cities,
        array $readings,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
    ): AirQualityComparison {
        $cityRepository = Mockery::mock(CityRepository::class);
        $cityRepository->shouldReceive('getBulgarianCities')->once()->andReturn($cities);

        $measurementRepository = Mockery::mock(MeasurementRepository::class);
        $measurementRepository->shouldReceive('getStationDailyValues')
            ->once()
            ->with($from, $to)
            ->andReturn($readings);

        return (new CalculateHistoricalComparisonService($cityRepository, $measurementRepository))
            ->calculate($from, $to);
    }

    /** @param list<ScenarioComparison> $scenarios */
    private function scenario(array $scenarios, StationSelectionScenario $expected): ScenarioComparison
    {
        foreach ($scenarios as $scenario) {
            if ($scenario->scenario === $expected) {
                return $scenario;
            }
        }

        self::fail('Expected station-selection scenario was not returned.');
    }

    /** @param list<CityComparisonResult> $results */
    private function cityResult(array $results, int $cityId): CityComparisonResult
    {
        foreach ($results as $result) {
            if ($result->cityId === $cityId) {
                return $result;
            }
        }

        self::fail('Expected city result was not returned.');
    }
}
