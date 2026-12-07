<?php

namespace Tests\Unit;

use App\DTOs\AirQuality\Eea\CityAlias;
use App\DTOs\AirQuality\Eea\IngestionContext;
use App\DTOs\AirQuality\Eea\RemoteFileMetadata;
use App\DTOs\AirQuality\Eea\StoredSourceFile;
use App\Providers\AirQuality\Contracts\EeaAirQualityProvider;
use App\Providers\AirQuality\Contracts\ParquetMeasurementReader;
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

    public function test_it_records_a_bad_download_without_archiving_or_importing_it(): void
    {
        $url = 'https://airquality-p-e1a.blob.core.windows.net/files/SPO-BG0075A_06001_100.parquet';
        $badBody = '<html>upstream proxy error</html>';
        $context = new IngestionContext(1, 1, 'e1a', 2, 4, '6001', 'ug.m-3', [new CityAlias(17, 'Varna')]);
        $repository = Mockery::mock(EeaIngestionRepository::class);
        $measurements = Mockery::mock(MeasurementRepository::class);
        $provider = Mockery::mock(EeaAirQualityProvider::class);

        $repository->shouldReceive('getContext')->once()->with('e1a')->andReturn($context);
        $repository->shouldReceive('startRun')->once()->with(1, 1)->andReturn(43);
        $repository->shouldReceive('upsertSamplingPoint')->once()->with(1, 17, 'SPO-BG0075A')->andReturn(7);
        $repository->shouldReceive('findLatestFile')->once()->andReturn(null);
        $repository->shouldReceive('findFileByHash')->never();
        $repository->shouldReceive('recordDownloadedFile')->never();
        $repository->shouldReceive('updateFileImportState')->never();
        $repository->shouldReceive('finishRun')->once()->withArgs(
            fn ($runId, $status, $result): bool => $runId === 43
                && $status === 'completed_with_errors'
                && $result->filesDiscovered === 1
                && $result->filesDownloaded === 0
                && $result->rowsSeen === 0
                && count($result->errors) === 1
                && str_contains($result->errors[0], 'Downloaded response is empty or is not a valid Parquet file.'),
        );

        $provider->shouldReceive('discoverParquetUrls')->once()->with('Varna', 2)->andReturn([$url]);
        $provider->shouldReceive('remoteMetadata')->once()->with($url)->andReturn(new RemoteFileMetadata('"bad-file"'));
        $provider->shouldReceive('downloadTo')->once()->with($url, Mockery::type('string'))
            ->andReturnUsing(function (string $url, string $temporaryPath) use ($badBody): void {
                file_put_contents($temporaryPath, $badBody);
                $this->assertFileExists($temporaryPath);
            });
        $measurements->shouldReceive('upsertSourceFileRows')->never();

        $service = new SyncEeaAirQualityService(
            $provider,
            $repository,
            $measurements,
            new FlowParquetMeasurementReader,
            new EeaFileValidator,
            new EeaMeasurementNormalizer,
        );
        $result = $service->sync('e1a');

        $this->assertFalse($result->succeeded());
        $this->assertCount(1, $result->errors);
        $this->assertSame([], Storage::disk('local')->allFiles('eea/e1a'));
    }

    public function test_it_flushes_imports_in_bounded_batches_without_losing_the_last_partial_batch(): void
    {
        $url = 'https://airquality-p-e1a.blob.core.windows.net/files/SPO-BG0075A_06001_100.parquet';
        $fixture = base_path('tests/Fixtures/eea_pm25_e1a.parquet');
        $sha256 = hash_file('sha256', $fixture);
        $context = new IngestionContext(1, 1, 'e1a', 2, 4, '6001', 'ug.m-3', [new CityAlias(17, 'Varna')]);
        $repository = Mockery::mock(EeaIngestionRepository::class);
        $measurements = Mockery::mock(MeasurementRepository::class);
        $provider = Mockery::mock(EeaAirQualityProvider::class);
        $reader = Mockery::mock(ParquetMeasurementReader::class);

        $repository->shouldReceive('getContext')->once()->with('e1a')->andReturn($context);
        $repository->shouldReceive('startRun')->once()->with(1, 1)->andReturn(44);
        $repository->shouldReceive('upsertSamplingPoint')->once()->with(1, 17, 'SPO-BG0075A')->andReturn(7);
        $repository->shouldReceive('findLatestFile')->once()->andReturn(null);
        $repository->shouldReceive('findFileByHash')->once()->with(1, $sha256)->andReturn(null);
        $repository->shouldReceive('recordDownloadedFile')->once()->withArgs(
            fn ($runId, $datasetId, $filename, $sourceUrl, $hash, $etag, $modified, $size, $uri): bool => $runId === 44
                && $datasetId === 1
                && $filename === 'SPO-BG0075A_06001_100.parquet'
                && $hash === $sha256
                && $etag === '"batch-v1"'
                && $size === filesize($fixture),
        )->andReturn(new StoredSourceFile(
            20,
            $sha256,
            '"batch-v1"',
            'eea/e1a/'.$sha256.'/SPO-BG0075A_06001_100.parquet',
            'downloaded',
        ));
        $repository->shouldReceive('updateFileImportState')->once()->with(20, 'processed', 501, 501, 0);
        $repository->shouldReceive('finishRun')->once()->withArgs(
            fn ($runId, $status, $result): bool => $runId === 44
                && $status === 'completed'
                && $result->rowsSeen === 501
                && $result->rowsStored === 501
                && $result->rowsRejected === 0,
        );

        $provider->shouldReceive('discoverParquetUrls')->once()->with('Varna', 2)->andReturn([$url]);
        $provider->shouldReceive('remoteMetadata')->once()->with($url)->andReturn(new RemoteFileMetadata('"batch-v1"'));
        $provider->shouldReceive('downloadTo')->once()->with($url, Mockery::type('string'))
            ->andReturnUsing(fn (string $url, string $path) => copy($fixture, $path));

        $measurements->shouldReceive('upsertSourceFileRows')->once()->ordered()->withArgs(
            fn ($sourceFileId, $records): bool => $sourceFileId === 20
                && count($records) === 500
                && $records[0]->sourceRowIndex === 0
                && $records[499]->sourceRowIndex === 499
                && $records[0]->qualityEligible
                && $records[499]->qualityEligible,
        );
        $measurements->shouldReceive('upsertSourceFileRows')->once()->ordered()->withArgs(
            fn ($sourceFileId, $records): bool => $sourceFileId === 20
                && count($records) === 1
                && $records[0]->sourceRowIndex === 500
                && $records[0]->qualityEligible,
        );

        $reader->shouldReceive('readRows')->once()->with(Mockery::type('string'))->andReturnUsing(
            static function (): \Generator {
                for ($index = 0; $index < 501; $index++) {
                    yield [
                        'Samplingpoint' => 'BG/SPO-BG0075A_06001_100',
                        'Pollutant' => '6001',
                        'Start' => '2025-01-01 00:00:00',
                        'End' => '2025-01-01 23:59:59',
                        'Value' => (string) ($index + 1),
                        'Unit' => 'ug.m-3',
                        'AggType' => 'day',
                        'Validity' => '1',
                        'Verification' => '1',
                    ];
                }
            },
        );

        $service = new SyncEeaAirQualityService(
            $provider,
            $repository,
            $measurements,
            $reader,
            new EeaFileValidator,
            new EeaMeasurementNormalizer,
        );
        $result = $service->sync('e1a');

        $this->assertTrue($result->succeeded());
        $this->assertSame(501, $result->rowsSeen);
        $this->assertSame(501, $result->rowsStored);
        $this->assertSame(0, $result->rowsRejected);
    }
}
