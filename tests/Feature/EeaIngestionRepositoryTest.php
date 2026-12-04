<?php

namespace Tests\Feature;

use App\DTOs\AirQuality\Eea\MeasurementRecord;
use App\DTOs\AirQuality\Eea\SyncResult;
use App\Repositories\Eloquent\EloquentEeaIngestionRepository;
use App\Repositories\Eloquent\EloquentMeasurementRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EeaIngestionRepositoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_persists_both_dataset_contexts_and_idempotent_source_file_rows(): void
    {
        $now = now();
        $sourceId = DB::table('air_quality_sources')->insertGetId([
            'code' => 'eea',
            'name' => 'European Environment Agency',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $cityId = DB::table('cities')->insertGetId([
            'country_code' => 'BG',
            'name' => 'Varna',
            'slug' => 'varna',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('source_city_names')->insert([
            'source_id' => $sourceId,
            'city_id' => $cityId,
            'external_name' => 'Varna',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $pollutantId = DB::table('pollutants')->insertGetId([
            'code' => 'PM2.5',
            'name' => 'Fine particulate matter',
            'preferred_unit' => 'ug.m-3',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $datasetIds = [];

        foreach (['e1a' => 2, 'e2a' => 1] as $datasetCode => $externalId) {
            $datasetId = DB::table('air_quality_datasets')->insertGetId([
                'source_id' => $sourceId,
                'code' => $datasetCode,
                'name' => strtoupper($datasetCode),
                'external_dataset_id' => $externalId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $datasetIds[$datasetCode] = $datasetId;
            DB::table('dataset_pollutants')->insert([
                'dataset_id' => $datasetId,
                'pollutant_id' => $pollutantId,
                'request_code' => 'PM2.5',
                'external_code' => '6001',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $repository = new EloquentEeaIngestionRepository;
        $dailyContext = $repository->getContext('e1a');
        $hourlyContext = $repository->getContext('e2a');

        $this->assertNotNull($dailyContext);
        $this->assertNotNull($hourlyContext);
        $this->assertSame(2, $dailyContext->externalDatasetId);
        $this->assertSame(1, $hourlyContext->externalDatasetId);
        $this->assertSame('Varna', $dailyContext->cities[0]->externalName);

        $runId = $repository->startRun($sourceId, $datasetIds['e1a']);
        $samplingPointId = $repository->upsertSamplingPoint($sourceId, $cityId, 'SPO-BG0075A');
        $this->assertSame($samplingPointId, $repository->upsertSamplingPoint($sourceId, $cityId, 'SPO-BG0075A'));

        $filename = 'SPO-BG0075A_06001_100.parquet';
        $sha256 = hash('sha256', 'test-file');
        $sourceFile = $repository->recordDownloadedFile(
            $runId,
            $datasetIds['e1a'],
            $filename,
            'https://example.blob.core.windows.net/'.$filename,
            $sha256,
            '"etag"',
            null,
            9,
            'eea/e1a/'.$sha256.'/'.$filename,
        );
        $measurements = new EloquentMeasurementRepository;
        $measurement = new MeasurementRecord(
            0,
            $samplingPointId,
            $pollutantId,
            'BG/SPO-BG0075A_06001_100',
            '6001',
            'log-id',
            '2025-01-01 00:00:00',
            '2025-01-02 00:00:00',
            '2025-01-01 00:00:00',
            '2025-01-02 00:00:00',
            '2025-01-01',
            '12.3',
            '12.3',
            'ug.m-3',
            'day',
            1,
            1,
            '2025-01-03 00:00:00',
            null,
            true,
            '{"Validity":"1"}',
        );
        $measurements->upsertSourceFileRows($sourceFile->id, [$measurement]);
        $measurements->upsertSourceFileRows($sourceFile->id, [$measurement]);
        $repository->updateFileImportState($sourceFile->id, 'processed', 1, 1, 0);

        $result = new SyncResult(1, 1, 1, 1, 0, 1, 1, 0, []);
        $repository->finishRun($runId, 'completed', $result);

        $this->assertSame(1, DB::table('sampling_points')->count());
        $this->assertSame(1, DB::table('measurements')->count());
        $this->assertTrue((bool) DB::table('measurements')->value('quality_eligible'));
        $this->assertSame('processed', DB::table('source_files')->value('status'));
        $this->assertSame('completed', DB::table('ingestion_runs')->where('id', $runId)->value('status'));
        $this->assertSame($sha256, $repository->findLatestFile($datasetIds['e1a'], $filename)?->sha256);
        $this->assertSame($sourceFile->id, $repository->findFileByHash($datasetIds['e1a'], $sha256)?->id);
    }
}
