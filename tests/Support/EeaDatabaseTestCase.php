<?php

namespace Tests\Support;

use App\Repositories\Contracts\EeaIngestionRepository;
use Database\Seeders\EeaStationMetadataSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

abstract class EeaDatabaseTestCase extends TestCase
{
    use RefreshDatabase;

    protected int $sourceId;

    protected int $e1aDatasetId;

    protected int $e2aDatasetId;

    protected int $pollutantId;

    private int $sourceFileSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('pgsql', DB::connection()->getDriverName(), 'Database integration tests must run against PostgreSQL.');
        $this->assertSame('clean_air_finder_test', DB::connection()->getDatabaseName(), 'Tests must use the dedicated disposable test database.');

        $this->seed([
            ReferenceDataSeeder::class,
            EeaStationMetadataSeeder::class,
        ]);

        $this->sourceId = (int) DB::table('air_quality_sources')->where('code', 'eea')->value('id');
        $this->e1aDatasetId = (int) DB::table('air_quality_datasets')
            ->where('source_id', $this->sourceId)
            ->where('code', 'e1a')
            ->value('id');
        $this->e2aDatasetId = (int) DB::table('air_quality_datasets')
            ->where('source_id', $this->sourceId)
            ->where('code', 'e2a')
            ->value('id');
        $this->pollutantId = (int) DB::table('pollutants')->where('code', 'PM2.5')->value('id');
    }

    protected function cityId(string $slug): int
    {
        return (int) DB::table('cities')
            ->where('country_code', 'BG')
            ->where('slug', $slug)
            ->value('id');
    }

    protected function samplingPointId(string $citySlug, string $stationEoiCode): int
    {
        return app(EeaIngestionRepository::class)->upsertSamplingPoint(
            $this->sourceId,
            $this->cityId($citySlug),
            'SPO-'.$stationEoiCode.'_06001_100',
        );
    }

    protected function sourceFileId(
        string $datasetCode,
        string $filename,
        string $status = 'processed',
        ?string $etag = null,
    ): int {
        $datasetId = $datasetCode === 'e1a' ? $this->e1aDatasetId : $this->e2aDatasetId;
        $now = now();
        $runId = (int) DB::table('ingestion_runs')->insertGetId([
            'source_id' => $this->sourceId,
            'dataset_id' => $datasetId,
            'status' => 'completed',
            'started_at' => $now,
            'finished_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $sequence = ++$this->sourceFileSequence;
        $sha256 = hash('sha256', $datasetCode.'|'.$filename.'|'.$sequence);

        return (int) DB::table('source_files')->insertGetId([
            'ingestion_run_id' => $runId,
            'dataset_id' => $datasetId,
            'filename' => $filename,
            'source_url' => 'https://fixture.blob.core.windows.net/'.$filename,
            'sha256' => $sha256,
            'remote_etag' => $etag,
            'archive_uri' => 'eea/'.$datasetCode.'/'.$sha256.'/'.$filename,
            'status' => $status,
            'rows_seen' => 0,
            'rows_stored' => 0,
            'rows_rejected' => 0,
            'downloaded_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** @param array<string, mixed> $overrides */
    protected function addMeasurement(
        int $sourceFileId,
        int $samplingPointId,
        string $date,
        string $value,
        int $sourceRowIndex,
        array $overrides = [],
    ): void {
        $timestamp = $date.' 00:00:00';
        $row = [
            'source_file_id' => $sourceFileId,
            'sampling_point_id' => $samplingPointId,
            'pollutant_id' => $this->pollutantId,
            'source_sampling_point' => 'BG/SPO-fixture',
            'source_pollutant_code' => '6001',
            'source_record_id' => 'row-'.$sourceRowIndex,
            'source_row_index' => $sourceRowIndex,
            'source_start' => $timestamp,
            'source_end' => $date.' 23:59:59',
            'start_at' => $timestamp,
            'end_at' => $date.' 23:59:59',
            'measurement_date' => $date,
            'measurement_value' => $value,
            'source_value' => $value,
            'source_unit' => 'ug.m-3',
            'aggregation_type' => 'day',
            'validity' => 1,
            'verification' => 1,
            'quality_eligible' => true,
            'result_time' => null,
            'data_capture' => null,
            'raw_payload' => json_encode(['Value' => $value], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('measurements')->insert(array_replace($row, $overrides));
    }
}
