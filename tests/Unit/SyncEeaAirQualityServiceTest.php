<?php

namespace Tests\Unit;

use App\DTOs\AirQuality\Eea\CityAlias;
use App\DTOs\AirQuality\Eea\IngestionContext;
use App\DTOs\AirQuality\Eea\RemoteFileMetadata;
use App\DTOs\AirQuality\Eea\StoredSourceFile;
use App\Providers\AirQuality\Contracts\EeaAirQualityProvider;
use App\Providers\AirQuality\Parquet\FlowParquetMeasurementReader;
use App\Repositories\Contracts\EeaIngestionRepository;
use App\Repositories\Contracts\MeasurementRepository;
use App\Services\AirQuality\Eea\EeaFileValidator;
use App\Services\AirQuality\Eea\EeaMeasurementNormalizer;
use App\Services\AirQuality\Eea\SyncEeaAirQualityService;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class SyncEeaAirQualityServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.eea.download_host_suffix' => 'blob.core.windows.net']);
        Storage::fake('local');
    }

    public function test_it_archives_parquet_and_persists_all_rows_with_quality_eligibility(): void
    {
        $url = 'https://airquality-p-e1a.blob.core.windows.net/files/SPO-BG0075A_06001_100.parquet';
        $fixture = base_path('tests/Fixtures/eea_pm25_e1a.parquet');
        $sha256 = hash_file('sha256', $fixture);
        $archiveUri = 'eea/e1a/'.$sha256.'/SPO-BG0075A_06001_100.parquet';
        $context = new IngestionContext(1, 1, 'e1a', 2, 4, '6001', 'ug.m-3', [new CityAlias(17, 'Varna')]);
        $repository = Mockery::mock(EeaIngestionRepository::class);
        $measurements = Mockery::mock(MeasurementRepository::class);
        $provider = Mockery::mock(EeaAirQualityProvider::class);

        $repository->shouldReceive('getContext')->once()->with('e1a')->andReturn($context);
        $repository->shouldReceive('startRun')->once()->with(1, 1)->andReturn(42);
        $repository->shouldReceive('upsertSamplingPoint')->once()->with(1, 17, 'SPO-BG0075A')->andReturn(7);
        $repository->shouldReceive('findLatestFile')->once()->andReturn(null);
        $repository->shouldReceive('findFileByHash')->once()->with(1, $sha256)->andReturn(null);
        $repository->shouldReceive('recordDownloadedFile')->once()->withArgs(
            fn ($runId, $datasetId, $filename, $sourceUrl, $hash, $etag, $modified, $size, $uri): bool => $runId === 42
                && $datasetId === 1
                && $filename === 'SPO-BG0075A_06001_100.parquet'
                && $sourceUrl === $url
                && $hash === $sha256
                && $etag === '"v1"'
                && $size === filesize($fixture)
                && $uri === $archiveUri,
        )->andReturn(new StoredSourceFile(19, $sha256, '"v1"', $archiveUri, 'downloaded'));
        $repository->shouldReceive('updateFileImportState')->once()->with(19, 'processed', 3, 3, 2);
        $repository->shouldReceive('finishRun')->once()->withArgs(
            fn ($runId, $status, $result): bool => $runId === 42
                && $status === 'completed'
                && $result->rowsSeen === 3
                && $result->rowsStored === 3
                && $result->rowsRejected === 2,
        );

        $provider->shouldReceive('discoverParquetUrls')->once()->with('Varna', 2)->andReturn([$url]);
        $provider->shouldReceive('remoteMetadata')->once()->with($url)->andReturn(new RemoteFileMetadata('"v1"', null));
        $provider->shouldReceive('downloadTo')->once()->with($url, Mockery::type('string'))
            ->andReturnUsing(fn (string $url, string $path) => copy($fixture, $path));
        $measurements->shouldReceive('upsertSourceFileRows')->once()->withArgs(
            fn ($sourceFileId, $records): bool => $sourceFileId === 19
                && count($records) === 3
                && $records[0]->qualityEligible === true
                && $records[1]->qualityEligible === false
                && $records[2]->qualityEligible === false
                && $records[0]->sourceRowIndex === 0
                && $records[2]->sourceRowIndex === 2,
        );

        $service = new SyncEeaAirQualityService(
            $provider,
            $repository,
            $measurements,
            new FlowParquetMeasurementReader,
            new EeaFileValidator,
            new EeaMeasurementNormalizer,
        );
        $result = $service->sync('e1a');

        $this->assertTrue($result->succeeded());
        $this->assertSame(1, $result->filesDownloaded);
        $this->assertSame(3, $result->rowsStored);
        $this->assertSame(2, $result->rowsRejected);
        $this->assertCount(1, Storage::disk('local')->allFiles('eea/e1a'));
    }
}
