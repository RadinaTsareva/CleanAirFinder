<?php

namespace Tests\Feature;

use App\DTOs\AirQuality\Eea\MeasurementRecord;
use App\Repositories\Eloquent\EloquentMeasurementRepository;
use Illuminate\Support\Facades\DB;
use Tests\Support\EeaDatabaseTestCase;

class EloquentMeasurementRepositoryTest extends EeaDatabaseTestCase
{
    public function test_it_reads_latest_verified_e1a_values_and_e2a_days_with_at_least_eighteen_valid_hours(): void
    {
        $rusePoint = $this->samplingPointId('ruse', 'BG0045A');
        $varnaPoint = $this->samplingPointId('varna', 'BG0075A');

        $oldRevision = $this->sourceFileId('e1a', 'SPO-BG0045A_06001_100.parquet');
        $latestProcessedRevision = $this->sourceFileId('e1a', 'SPO-BG0045A_06001_100.parquet');
        $laterFailedRevision = $this->sourceFileId(
            'e1a',
            'SPO-BG0045A_06001_100.parquet',
            'processing_failed',
        );
        $failedOnlyFile = $this->sourceFileId('e1a', 'SPO-BG0045A_failed.parquet', 'processing_failed');
        $olderHourlyRevision = $this->sourceFileId('e2a', 'SPO-BG0045A_06001_100.parquet');
        $hourlyFile = $this->sourceFileId('e2a', 'SPO-BG0045A_06001_100.parquet');
        $laterFailedHourlyRevision = $this->sourceFileId(
            'e2a',
            'SPO-BG0045A_06001_100.parquet',
            'processing_failed',
        );

        $this->addMeasurement($oldRevision, $rusePoint, '2025-01-01', '900', 0);
        $this->addMeasurement($latestProcessedRevision, $rusePoint, '2025-01-01', '10', 0);
        $this->addMeasurement($latestProcessedRevision, $rusePoint, '2025-01-01', '20', 1);
        $this->addMeasurement($latestProcessedRevision, $rusePoint, '2025-01-03', '30', 2);
        $this->addMeasurement($laterFailedRevision, $rusePoint, '2025-01-02', '8000', 0);
        $this->addMeasurement($failedOnlyFile, $rusePoint, '2025-01-02', '7000', 0);
        for ($hour = 0; $hour < 18; $hour++) {
            $start = sprintf('2025-01-02 %02d:00:00', $hour);
            $this->addMeasurement($hourlyFile, $rusePoint, '2025-01-02', (string) ($hour + 1), $hour, [
                'source_start' => $start,
                'source_end' => date('Y-m-d H:i:s', strtotime($start.' +1 hour')),
                'start_at' => $start,
                'end_at' => date('Y-m-d H:i:s', strtotime($start.' +1 hour')),
                'aggregation_type' => 'hour',
            ]);
        }
        for ($hour = 0; $hour < 17; $hour++) {
            $start = sprintf('2025-01-03 %02d:00:00', $hour);
            $this->addMeasurement($hourlyFile, $rusePoint, '2025-01-03', '99', 100 + $hour, [
                'source_start' => $start,
                'source_end' => date('Y-m-d H:i:s', strtotime($start.' +1 hour')),
                'start_at' => $start,
                'end_at' => date('Y-m-d H:i:s', strtotime($start.' +1 hour')),
                'aggregation_type' => 'hour',
            ]);
        }
        $this->addMeasurement($hourlyFile, $rusePoint, '2025-01-03', '99', 300, [
            'source_start' => '2025-01-03 00:00:00',
            'source_end' => '2025-01-03 01:00:00',
            'start_at' => '2025-01-03 00:00:00',
            'end_at' => '2025-01-03 01:00:00',
            'aggregation_type' => 'hour',
        ]);
        $this->addMeasurement($hourlyFile, $rusePoint, '2025-01-03', '99', 301, [
            'source_start' => '2025-01-03 17:00:00',
            'source_end' => '2025-01-03 19:00:00',
            'start_at' => '2025-01-03 17:00:00',
            'end_at' => '2025-01-03 19:00:00',
            'aggregation_type' => 'hour',
        ]);
        $this->addMeasurement($olderHourlyRevision, $rusePoint, '2025-01-02', '999', 0, [
            'source_start' => '2025-01-02 00:00:00',
            'source_end' => '2025-01-02 01:00:00',
            'start_at' => '2025-01-02 00:00:00',
            'end_at' => '2025-01-02 01:00:00',
            'aggregation_type' => 'hour',
        ]);
        $this->addMeasurement($laterFailedHourlyRevision, $rusePoint, '2025-01-02', '9999', 0, [
            'source_start' => '2025-01-02 00:00:00',
            'source_end' => '2025-01-02 01:00:00',
            'start_at' => '2025-01-02 00:00:00',
            'end_at' => '2025-01-02 01:00:00',
            'aggregation_type' => 'hour',
        ]);
        $this->addMeasurement($hourlyFile, $rusePoint, '2025-01-02', '999', 200, [
            'source_start' => '2025-01-02 00:00:00',
            'source_end' => '2025-01-02 01:00:00',
            'start_at' => '2025-01-02 00:00:00',
            'end_at' => '2025-01-02 01:00:00',
            'aggregation_type' => 'hour',
            'validity' => -1,
            'quality_eligible' => false,
        ]);
        $this->addMeasurement($latestProcessedRevision, $varnaPoint, '2025-01-02', '7', 3);

        $this->addMeasurement($latestProcessedRevision, $rusePoint, '2025-01-02', '500', 4, [
            'validity' => -1,
            'quality_eligible' => false,
        ]);
        $this->addMeasurement($latestProcessedRevision, $rusePoint, '2025-01-02', '501', 5, [
            'verification' => 3,
            'quality_eligible' => false,
        ]);
        $this->addMeasurement($latestProcessedRevision, $rusePoint, '2025-01-02', '502', 6, [
            'quality_eligible' => false,
        ]);
        $this->addMeasurement($latestProcessedRevision, $rusePoint, '2025-01-02', '503', 7, [
            'source_unit' => 'mg.m-3',
        ]);
        $this->addMeasurement($latestProcessedRevision, $rusePoint, '2024-12-31', '504', 8);
        $this->addMeasurement($latestProcessedRevision, $rusePoint, '2025-01-04', '505', 9);
        $this->addMeasurement($latestProcessedRevision, $rusePoint, '2025-01-02', '506', 10, [
            'measurement_value' => null,
        ]);

        $pm10Id = (int) DB::table('pollutants')->insertGetId([
            'code' => 'PM10',
            'name' => 'Particulate matter less than 10 micrometres',
            'preferred_unit' => 'ug.m-3',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->addMeasurement($latestProcessedRevision, $rusePoint, '2025-01-02', '507', 11, [
            'pollutant_id' => $pm10Id,
            'source_pollutant_code' => '10',
        ]);

        $citylessPoint = (int) DB::table('sampling_points')->insertGetId([
            'source_id' => $this->sourceId,
            'station_id' => null,
            'city_id' => null,
            'external_id' => 'SPO-BG9999A_06001_100',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->addMeasurement($latestProcessedRevision, $citylessPoint, '2025-01-02', '508', 12);

        $values = app(EloquentMeasurementRepository::class)->getStationDailyValues(
            new \DateTimeImmutable('2025-01-01'),
            new \DateTimeImmutable('2025-01-03'),
        );

        $this->assertCount(4, $values);

        $byCityAndDate = [];

        foreach ($values as $value) {
            $byCityAndDate[$value->cityId][$value->date] = $value;
        }

        $this->assertEqualsWithDelta(15.0, $byCityAndDate[$this->cityId('ruse')]['2025-01-01']->value, 0.000001);
        $this->assertSame($this->cityId('ruse'), $byCityAndDate[$this->cityId('ruse')]['2025-01-01']->cityId);
        $this->assertSame('2025-01-03', $byCityAndDate[$this->cityId('ruse')]['2025-01-03']->date);
        $this->assertEqualsWithDelta(30.0, $byCityAndDate[$this->cityId('ruse')]['2025-01-03']->value, 0.000001);
        $this->assertNull($byCityAndDate[$this->cityId('varna')]['2025-01-02']->stationArea);
        $this->assertEqualsWithDelta(7.0, $byCityAndDate[$this->cityId('varna')]['2025-01-02']->value, 0.000001);
        $this->assertEqualsWithDelta(9.5, $byCityAndDate[$this->cityId('ruse')]['2025-01-02']->value, 0.000001);
        $this->assertSame('e2a', $byCityAndDate[$this->cityId('ruse')]['2025-01-02']->datasetCode);
        $this->assertSame('e1a', $byCityAndDate[$this->cityId('ruse')]['2025-01-03']->datasetCode);
        $this->assertEqualsWithDelta(30.0, $byCityAndDate[$this->cityId('ruse')]['2025-01-03']->value, 0.000001);
    }

    public function test_upserting_the_same_source_row_replaces_its_values_without_creating_a_duplicate(): void
    {
        $pointId = $this->samplingPointId('ruse', 'BG0045A');
        $sourceFileId = $this->sourceFileId('e1a', 'SPO-BG0045A_06001_100.parquet');
        $repository = app(EloquentMeasurementRepository::class);

        $repository->upsertSourceFileRows($sourceFileId, [
            $this->measurementRecord($pointId, '12.3', 1, true),
        ]);
        $repository->upsertSourceFileRows($sourceFileId, [
            $this->measurementRecord($pointId, '14.8', 3, false),
        ]);

        $stored = DB::table('measurements')->where('source_file_id', $sourceFileId)->get();

        $this->assertCount(1, $stored);
        $this->assertEqualsWithDelta(14.8, (float) $stored[0]->measurement_value, 0.000001);
        $this->assertSame(3, (int) $stored[0]->verification);
        $this->assertFalse((bool) $stored[0]->quality_eligible);
        $this->assertJsonStringEqualsJsonString('{"Value":"14.8","Verification":"3"}', $stored[0]->raw_payload);
    }

    private function measurementRecord(int $samplingPointId, string $value, int $verification, bool $eligible): MeasurementRecord
    {
        return new MeasurementRecord(
            sourceRowIndex: 0,
            samplingPointId: $samplingPointId,
            pollutantId: $this->pollutantId,
            sourceSamplingPoint: 'BG/SPO-BG0045A_06001_100',
            sourcePollutantCode: '6001',
            sourceRecordId: 'source-row-0',
            sourceStart: '2025-01-01 00:00:00',
            sourceEnd: '2025-01-01 23:59:59',
            startAt: '2025-01-01 00:00:00',
            endAt: '2025-01-01 23:59:59',
            measurementDate: '2025-01-01',
            measurementValue: $value,
            sourceValue: $value,
            sourceUnit: 'ug.m-3',
            aggregationType: 'day',
            validity: 1,
            verification: $verification,
            resultTime: null,
            dataCapture: null,
            qualityEligible: $eligible,
            rawPayload: json_encode(['Value' => $value, 'Verification' => (string) $verification], JSON_THROW_ON_ERROR),
        );
    }
}
