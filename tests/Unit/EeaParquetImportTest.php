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
