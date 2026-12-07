<?php

namespace Tests\Unit;

use App\DTOs\AirQuality\Eea\CityAlias;
use App\DTOs\AirQuality\Eea\IngestionContext;
use App\Providers\AirQuality\Parquet\FlowParquetMeasurementReader;
use App\Services\AirQuality\Eea\EeaMeasurementNormalizer;
use Tests\TestCase;

class EeaParquetImportTest extends TestCase
{
    public function test_it_reads_and_marks_daily_rows_using_the_confirmed_quality_flags(): void
    {
        $context = $this->context('e1a', 2);
        $reader = new FlowParquetMeasurementReader;
        $normalizer = new EeaMeasurementNormalizer;
        $rows = iterator_to_array($reader->readRows(base_path('tests/Fixtures/eea_pm25_e1a.parquet')));

        $valid = $normalizer->normalize($rows[0], 0, 7, 'SPO-BG0075A_06001_100', $context);
        $invalidValidity = $normalizer->normalize($rows[1], 1, 7, 'SPO-BG0075A_06001_100', $context);
        $invalidVerification = $normalizer->normalize($rows[2], 2, 7, 'SPO-BG0075A_06001_100', $context);

        $this->assertCount(3, $rows);
        $this->assertTrue($valid->qualityEligible);
        $this->assertFalse($invalidValidity->qualityEligible);
        $this->assertSame(-1, $invalidValidity->validity);
        $this->assertFalse($invalidVerification->qualityEligible);
        $this->assertSame(1, $invalidVerification->validity);
        $this->assertSame(3, $invalidVerification->verification);
        $this->assertSame('2025-01-01 00:00:00.000000', $valid->startAt);
        $this->assertSame('2025-01-01 00:00:00.000000', $valid->sourceStart);
        $this->assertSame('BG/SPO-BG0075A_06001_100', $valid->sourceSamplingPoint);
    }

    public function test_it_keeps_e2a_hourly_timestamps_as_source_wall_clock_values(): void
    {
        $context = $this->context('e2a', 1);
        $reader = new FlowParquetMeasurementReader;
        $normalizer = new EeaMeasurementNormalizer;
        $row = iterator_to_array($reader->readRows(base_path('tests/Fixtures/eea_pm25_e2a.parquet')))[0];

        $record = $normalizer->normalize($row, 0, 8, 'SPO-BG0050A_06001_100', $context);

        $this->assertTrue($record->qualityEligible);
        $this->assertSame('2026-12-03 10:00:00.000000', $record->startAt);
        $this->assertSame('2026-12-03 10:00:00.000000', $record->sourceStart);
        $this->assertSame('hour', $record->aggregationType);
    }

    public function test_each_quality_rule_is_required_and_source_fields_are_preserved_for_audit(): void
    {
        $context = $this->context('e1a', 2);
        $normalizer = new EeaMeasurementNormalizer;
        $validRow = [
            'Samplingpoint' => 'BG/SPO-BG0075A_06001_100',
            'Pollutant' => '6001',
            'Start' => '2025-01-01 00:00:00',
            'End' => '2025-01-01 23:59:59',
            'Value' => '12.3',
            'Unit' => 'ug.m-3',
            'AggType' => 'day',
            'Validity' => '1',
            'Verification' => '1',
            'ResultTime' => '2025-01-03 00:00:00',
            'DataCapture' => '85.5',
            'UnrecognizedSourceColumn' => 'preserve-me',
        ];
        $invalidRows = [
            'invalid validity flag' => ['Validity' => '-1'],
            'invalid verification flag' => ['Verification' => '3'],
            'wrong pollutant' => ['Pollutant' => '10'],
            'wrong unit' => ['Unit' => 'mg.m-3'],
            'wrong aggregation' => ['AggType' => 'hour'],
            'non-numeric value' => ['Value' => 'below detection'],
            'missing start time' => ['Start' => null],
            'malformed end time' => ['End' => '2025-01-02T00:00:00+02:00'],
            'different sampling point' => ['Samplingpoint' => 'BG/SPO-BG0001A_06001_100'],
        ];

        $valid = $normalizer->normalize($validRow, 0, 17, 'SPO-BG0075A_06001_100', $context);
        $payload = json_decode($valid->rawPayload, true, flags: JSON_THROW_ON_ERROR);

        $this->assertTrue($valid->qualityEligible);
        $this->assertSame('12.3', $valid->measurementValue);
        $this->assertSame('2025-01-01', $valid->measurementDate);
        $this->assertSame('preserve-me', $payload['UnrecognizedSourceColumn']);
        $this->assertSame('85.5', $payload['DataCapture']);

        foreach ($invalidRows as $reason => $overrides) {
            $row = array_replace($validRow, $overrides);
            $record = $normalizer->normalize($row, 1, 17, 'SPO-BG0075A_06001_100', $context);

            $this->assertFalse($record->qualityEligible, $reason);
            $this->assertSame(json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $record->rawPayload, $reason);
        }

        $invalidValue = $normalizer->normalize(
            array_replace($validRow, ['Value' => 'below detection']),
            2,
            17,
            'SPO-BG0075A_06001_100',
            $context,
        );
        $this->assertNull($invalidValue->measurementValue);
        $this->assertSame('below detection', $invalidValue->sourceValue);

        $mismatchedPoint = $normalizer->normalize(
            array_replace($validRow, ['Samplingpoint' => 'BG/SPO-BG0001A_06001_100']),
            3,
            17,
            'SPO-BG0075A_06001_100',
            $context,
        );
        $this->assertNull($mismatchedPoint->samplingPointId);
    }

    private function context(string $datasetCode, int $externalDatasetId): IngestionContext
    {
        return new IngestionContext(
            sourceId: 1,
            datasetId: $datasetCode === 'e1a' ? 1 : 2,
            datasetCode: $datasetCode,
            externalDatasetId: $externalDatasetId,
            pollutantId: 4,
            externalPollutantCode: '6001',
            preferredUnit: 'ug.m-3',
            cities: [new CityAlias(1, 'Varna')],
        );
    }
}
