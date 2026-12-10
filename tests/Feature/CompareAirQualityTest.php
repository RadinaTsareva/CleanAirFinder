<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\EeaDatabaseTestCase;

class CompareAirQualityTest extends EeaDatabaseTestCase
{
    public function test_it_renders_all_cities_and_discloses_when_operational_e2a_contributes(): void
    {
        Http::preventStrayRequests();

        $rusePoint = $this->samplingPointId('ruse', 'BG0045A');
        $sofiaUrbanPoint = $this->samplingPointId('sofia', 'BG0050A');
        $sofiaRuralPoint = $this->samplingPointId('sofia', 'BG0070A');
        $varnaPoint = $this->samplingPointId('varna', 'BG0075A');
        $ruseFile = $this->sourceFileId('e1a', 'ruse.parquet');
        $sofiaFile = $this->sourceFileId('e1a', 'sofia.parquet');
        $varnaFile = $this->sourceFileId('e1a', 'varna.parquet');
        $varnaHourlyFile = $this->sourceFileId('e2a', 'varna-hourly.parquet');

        for ($day = 1; $day <= 4; $day++) {
            $date = sprintf('2025-01-%02d', $day);
            $this->addMeasurement($ruseFile, $rusePoint, $date, '10', $day);
            $this->addMeasurement($sofiaFile, $sofiaUrbanPoint, $date, '20', $day);

            if ($day <= 3) {
                $this->addMeasurement($varnaFile, $varnaPoint, $date, '5', $day);
            }
        }

        for ($day = 1; $day <= 4; $day++) {
            $this->addMeasurement($sofiaFile, $sofiaRuralPoint, sprintf('2025-01-%02d', $day), '1', 10 + $day, [
                'source_sampling_point' => 'BG/SPO-BG0070A_06001_100',
                'source_record_id' => 'rural-'.$day,
            ]);
        }

        for ($hour = 0; $hour < 18; $hour++) {
            $start = sprintf('2025-01-04 %02d:00:00', $hour);
            $this->addMeasurement($varnaHourlyFile, $varnaPoint, '2025-01-04', '5', 100 + $hour, [
                'source_sampling_point' => 'BG/SPO-BG0075A_06001_100',
                'source_start' => $start,
                'source_end' => date('Y-m-d H:i:s', strtotime($start.' +1 hour')),
                'start_at' => $start,
                'end_at' => date('Y-m-d H:i:s', strtotime($start.' +1 hour')),
                'aggregation_type' => 'hour',
            ]);
        }

        $response = $this->get('/compare?from=2025-01-01&to=2025-01-04');
        $content = $response->getContent();

        $response->assertOk()
            ->assertSee('Само urban станции')
            ->assertSee('Urban, suburban и без тип')
            ->assertSee('Всички налични станции')
            ->assertSee('Русе')
            ->assertSee('Варна')
            ->assertSee('Няма данни')
            ->assertSee('Период: 01.01.2025 – 04.01.2025')
            ->assertSee('4 календарни дни')
            ->assertSee('Включва оперативни E2a данни')
            ->assertSee('не счита за официално валидирани');

        $this->assertSame(17, substr_count($content, '<th scope="row">'));
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $comparison = $response->viewData('comparison');
        $this->assertSame('Русе', $comparison->scenarios[0]->winners[0]->cityName);
        $this->assertSame('Варна', $comparison->scenarios[1]->winners[0]->cityName);
        $this->assertSame('Варна', $comparison->scenarios[2]->winners[0]->cityName);
        $this->assertSame(20.0, $this->cityResult($comparison->scenarios[0]->cities, 'София')->average);
        $this->assertSame(10.5, $this->cityResult($comparison->scenarios[2]->cities, 'София')->average);
        $this->assertFalse($this->cityResult($comparison->scenarios[0]->cities, 'Варна')->usesOperationalE2a);
        $this->assertTrue($this->cityResult($comparison->scenarios[1]->cities, 'Варна')->usesOperationalE2a);
        $this->assertTrue($this->cityResult($comparison->scenarios[2]->cities, 'Варна')->usesOperationalE2a);
        $this->assertCount(17, $comparison->cityRows);
        $this->assertSame(33, DB::table('measurements')->count());
    }

    public function test_it_rejects_a_reversed_date_range(): void
    {
        $this->get('/compare?from=2025-01-05&to=2025-01-04')
            ->assertRedirect()
            ->assertSessionHasErrors(['to']);
    }

    public function test_it_rejects_an_impossible_calendar_date_without_silently_adjusting_it(): void
    {
        $this->get('/compare?from=2025-02-30&to=2025-03-01')
            ->assertRedirect()
            ->assertSessionHasErrors(['from']);
    }

    public function test_it_rejects_future_dates_using_the_bulgarian_calendar_date(): void
    {
        $this->travelTo(new \DateTimeImmutable('2026-12-07 12:00:00 Europe/Sofia'));

        $this->get('/compare?from=2026-12-08&to=2026-12-08')
            ->assertRedirect()
            ->assertSessionHasErrors(['from', 'to']);
    }

    public function test_a_period_without_qualifying_measurements_has_no_winner_and_keeps_all_cities_visible(): void
    {
        Http::preventStrayRequests();

        $response = $this->get('/compare?from=2025-06-01&to=2025-06-30');
        $comparison = $response->viewData('comparison');

        $response->assertOk()
            ->assertSee('Няма надежден резултат')
            ->assertSee('Няма данни');

        $this->assertCount(3, $comparison->scenarios);
        $this->assertSame([[], [], []], array_map(
            static fn ($scenario): array => $scenario->winners,
            $comparison->scenarios,
        ));
        $this->assertCount(17, $comparison->cityRows);
        $this->assertSame(0, DB::table('measurements')->count());
    }

    private function cityResult(array $results, string $cityName): object
    {
        foreach ($results as $result) {
            if ($result->cityName === $cityName) {
                return $result;
            }
        }

        self::fail('Expected city result was not returned.');
    }
}
