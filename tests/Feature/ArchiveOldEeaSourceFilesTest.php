<?php

namespace Tests\Feature;

use App\Providers\AirQuality\Contracts\EeaAirQualityProvider;
use App\Repositories\Contracts\ArchiveRepository;
use App\Services\AirQuality\Archive\ArchiveOldEeaSourceFilesService;
use App\Services\AirQuality\Archive\RestoreArchivedEeaMeasurementsService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\EeaDatabaseTestCase;

final class ArchiveOldEeaSourceFilesTest extends EeaDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00', 'Europe/Sofia'));
        config([
            'air_quality_archive.enabled' => true,
            'air_quality_archive.disk' => 's3',
            'air_quality_archive.retention_months' => 36,
            'air_quality_archive.batch_size' => 2,
        ]);
        Storage::fake('local');
        Storage::fake('s3');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_selects_files_with_old_dated_rows_including_mixed_age_files(): void
    {
        $samplingPointId = $this->samplingPointId('varna', 'BG0075A');
        $oldFile = $this->archiveCandidate('old.parquet');
        $this->addMeasurement($oldFile, $samplingPointId, '2023-12-08', '10.0', 0);
        $this->addMeasurement($oldFile, $samplingPointId, '2023-12-08', '11.0', 1);

        $boundaryFile = $this->archiveCandidate('boundary.parquet');
        $this->addMeasurement($boundaryFile, $samplingPointId, '2023-12-09', '12.0', 0);

        $mixedFile = $this->archiveCandidate('mixed.parquet');
        $this->addMeasurement($mixedFile, $samplingPointId, '2023-12-08', '13.0', 0);
        $this->addMeasurement($mixedFile, $samplingPointId, '2023-12-10', '14.0', 1);

        $missingDateFile = $this->archiveCandidate('missing-date.parquet');
        $this->addMeasurement($missingDateFile, $samplingPointId, '2023-12-08', '15.0', 0, [
            'measurement_date' => null,
        ]);

        $repository = app(ArchiveRepository::class);
        $files = $repository->getEligibleSourceFiles('2023-12-09', 0, 100);

        $this->assertCount(2, $files);
        $this->assertSame($oldFile, $files[0]->id);
        $this->assertSame(2, $files[0]->oldMeasurementCount);
        $this->assertSame($mixedFile, $files[1]->id);
        $this->assertSame(1, $files[1]->oldMeasurementCount);
    }

    public function test_dry_run_records_candidates_without_copying_or_changing_source_data(): void
    {
        $fileId = $this->makeStoredOldFile('dry-run.parquet', '2023-12-08');
        $sourceUri = DB::table('source_files')->where('id', $fileId)->value('archive_uri');

        $result = app(ArchiveOldEeaSourceFilesService::class)->run(false);

        $this->assertTrue($result->dryRun);
        $this->assertSame(1, $result->filesConsidered);
        $this->assertSame(0, $result->filesArchived);
        $this->assertSame('dry_run', DB::table('archive_runs')->where('id', $result->runId)->value('status'));
        $this->assertSame('pending', DB::table('source_files')->where('id', $fileId)->value('archive_status'));
        $this->assertNull(DB::table('source_files')->where('id', $fileId)->value('remote_archive_uri'));
        Storage::disk('local')->assertExists($sourceUri);
        Storage::disk('s3')->assertMissing($sourceUri);
    }

    public function test_it_verifies_the_archive_before_purging_old_rows_and_retains_both_files(): void
    {
        $fileId = $this->makeStoredOldFile('verified.parquet', '2023-12-08');
        $sourceFile = DB::table('source_files')->where('id', $fileId)->first();

        $result = app(ArchiveOldEeaSourceFilesService::class)->run(true);

        $this->assertSame(1, $result->filesArchived);
        $this->assertSame(0, $result->filesFailed);
        $this->assertSame('completed', DB::table('archive_runs')->where('id', $result->runId)->value('status'));
        $this->assertSame('archived', DB::table('source_files')->where('id', $fileId)->value('archive_status'));
        $this->assertSame($sourceFile->archive_uri, DB::table('source_files')->where('id', $fileId)->value('remote_archive_uri'));
        $this->assertNotNull(DB::table('source_files')->where('id', $fileId)->value('archive_verified_at'));
        $this->assertSame(1, $result->measurementRowsDeleted);
        $this->assertSame(1, (int) DB::table('archive_runs')->where('id', $result->runId)->value('measurement_rows_deleted'));
        $this->assertSame(0, (int) DB::table('measurements')->where('source_file_id', $fileId)->count());
        $this->assertFalse((bool) DB::table('source_files')->where('id', $fileId)->value('measurements_available'));
        $this->assertNotNull(DB::table('source_files')->where('id', $fileId)->value('measurements_purged_at'));
        Storage::disk('local')->assertExists($sourceFile->archive_uri);
        Storage::disk('s3')->assertExists($sourceFile->archive_uri);
    }

    public function test_it_keeps_recent_rows_from_a_mixed_age_file(): void
    {
        $fileId = $this->archiveCandidate('mixed-retention.parquet');
        $samplingPointId = $this->samplingPointId('varna', 'BG0075A');
        $this->addMeasurement($fileId, $samplingPointId, '2023-12-08', '10.0', 0);
        $this->addMeasurement($fileId, $samplingPointId, '2023-12-10', '11.0', 1);

        $sourceFile = DB::table('source_files')->where('id', $fileId)->first();
        $contents = 'mixed-age Parquet fixture';
        Storage::disk('local')->put($sourceFile->archive_uri, $contents);
        DB::table('source_files')->where('id', $fileId)->update([
            'sha256' => hash('sha256', $contents),
            'file_size_bytes' => strlen($contents),
        ]);

        $result = app(ArchiveOldEeaSourceFilesService::class)->run(true);

        $this->assertSame(1, $result->measurementRowsDeleted);
        $this->assertSame(['2023-12-10'], DB::table('measurements')
            ->where('source_file_id', $fileId)
            ->pluck('measurement_date')
            ->all());
        $this->assertTrue((bool) DB::table('source_files')->where('id', $fileId)->value('measurements_available'));
        Storage::disk('s3')->assertExists($sourceFile->archive_uri);
    }

    public function test_it_restores_measurements_from_a_verified_bucket_object(): void
    {
        $this->samplingPointId('varna', 'BG0075A');
        $fileId = $this->sourceFileId('e1a', 'SPO-BG0075A_06001_100.parquet');
        $archiveUri = DB::table('source_files')->where('id', $fileId)->value('archive_uri');
        $contents = file_get_contents(base_path('tests/Fixtures/eea_pm25_e1a.parquet'));

        DB::table('source_files')->where('id', $fileId)->update([
            'sha256' => hash('sha256', $contents),
            'file_size_bytes' => strlen($contents),
            'rows_seen' => 3,
            'archive_status' => 'archived',
            'remote_archive_uri' => $archiveUri,
            'archive_verified_at' => now(),
            'measurements_available' => false,
            'measurements_purged_at' => now(),
            'measurements_purged_count' => 3,
        ]);
        Storage::disk('s3')->put($archiveUri, $contents);

        $rowsRestored = app(RestoreArchivedEeaMeasurementsService::class)->restore($fileId);

        $this->assertSame(3, $rowsRestored);
        $this->assertSame(3, (int) DB::table('measurements')->where('source_file_id', $fileId)->count());
        $this->assertTrue((bool) DB::table('source_files')->where('id', $fileId)->value('measurements_available'));
        $this->assertNotNull(DB::table('source_files')->where('id', $fileId)->value('measurements_restored_at'));
        Storage::disk('s3')->assertExists($archiveUri);
    }

    public function test_it_records_checksum_failures_and_retries_the_source_file_on_a_later_run(): void
    {
        $fileId = $this->archiveCandidate('corrupted.parquet');
        $samplingPointId = $this->samplingPointId('varna', 'BG0075A');
        $this->addMeasurement($fileId, $samplingPointId, '2023-12-08', '10.0', 0);
        $sourceFile = DB::table('source_files')->where('id', $fileId)->first();
        $expectedContents = 'original Parquet fixture';
        DB::table('source_files')->where('id', $fileId)->update([
            'sha256' => hash('sha256', $expectedContents),
            'file_size_bytes' => strlen($expectedContents),
        ]);
        Storage::disk('local')->put($sourceFile->archive_uri, 'altered bytes');

        $firstResult = app(ArchiveOldEeaSourceFilesService::class)->run(true);

        $this->assertSame(0, $firstResult->filesArchived);
        $this->assertSame(1, $firstResult->filesFailed);
        $this->assertSame('completed_with_errors', DB::table('archive_runs')->where('id', $firstResult->runId)->value('status'));
        $this->assertSame('failed', DB::table('source_files')->where('id', $fileId)->value('archive_status'));
        $this->assertNotNull(DB::table('source_files')->where('id', $fileId)->value('archive_error'));
        Storage::disk('s3')->assertMissing($sourceFile->archive_uri);

        Storage::disk('local')->put($sourceFile->archive_uri, $expectedContents);
        $retryResult = app(ArchiveOldEeaSourceFilesService::class)->run(true);

        $this->assertSame(1, $retryResult->filesArchived);
        $this->assertSame('archived', DB::table('source_files')->where('id', $fileId)->value('archive_status'));
        $this->assertSame(2, (int) DB::table('source_files')->where('id', $fileId)->value('archive_attempts'));
        Storage::disk('s3')->assertExists($sourceFile->archive_uri);
    }

    public function test_it_redownloads_a_missing_local_file_from_its_recorded_eea_url(): void
    {
        $fileId = $this->archiveCandidate('redownload.parquet');
        $samplingPointId = $this->samplingPointId('varna', 'BG0075A');
        $this->addMeasurement($fileId, $samplingPointId, '2023-12-08', '10.0', 0);
        $sourceFile = DB::table('source_files')->where('id', $fileId)->first();
        $contents = 're-downloaded Parquet fixture';
        DB::table('source_files')->where('id', $fileId)->update([
            'source_url' => 'https://fixture.blob.core.windows.net/redownload.parquet',
            'sha256' => hash('sha256', $contents),
            'file_size_bytes' => strlen($contents),
        ]);

        $provider = \Mockery::mock(EeaAirQualityProvider::class);
        $provider->shouldReceive('downloadTo')
            ->once()
            ->with('https://fixture.blob.core.windows.net/redownload.parquet', \Mockery::type('string'))
            ->andReturnUsing(function (string $url, string $temporaryPath) use ($contents): void {
                file_put_contents($temporaryPath, $contents);
            });
        $this->app->instance(EeaAirQualityProvider::class, $provider);

        $result = app(ArchiveOldEeaSourceFilesService::class)->run(true);

        $this->assertSame(1, $result->filesArchived);
        $this->assertSame('archived', DB::table('source_files')->where('id', $fileId)->value('archive_status'));
        Storage::disk('s3')->assertExists($sourceFile->archive_uri);
    }

    public function test_archived_files_are_not_selected_again_on_the_next_run(): void
    {
        $fileId = $this->makeStoredOldFile('once.parquet', '2023-12-08');

        app(ArchiveOldEeaSourceFilesService::class)->run(true);
        $nextResult = app(ArchiveOldEeaSourceFilesService::class)->run(true);

        $this->assertSame(0, $nextResult->filesConsidered);
        $this->assertSame('archived', DB::table('source_files')->where('id', $fileId)->value('archive_status'));
    }

    public function test_archive_execution_is_rejected_when_archiving_is_disabled(): void
    {
        config(['air_quality_archive.enabled' => false]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Archiving is disabled');

        app(ArchiveOldEeaSourceFilesService::class)->run(true);
    }

    private function makeStoredOldFile(string $filename, string $date): int
    {
        $fileId = $this->archiveCandidate($filename);
        $samplingPointId = $this->samplingPointId('varna', 'BG0075A');
        $this->addMeasurement($fileId, $samplingPointId, $date, '10.0', 0);

        $file = DB::table('source_files')->where('id', $fileId)->first();
        $contents = 'verified Parquet fixture';
        Storage::disk('local')->put($file->archive_uri, $contents);
        DB::table('source_files')->where('id', $fileId)->update([
            'sha256' => hash('sha256', $contents),
            'file_size_bytes' => strlen($contents),
        ]);

        return $fileId;
    }

    private function archiveCandidate(string $filename): int
    {
        $fileId = $this->sourceFileId('e1a', $filename);
        DB::table('source_files')->where('id', $fileId)->update([
            'file_size_bytes' => 20,
        ]);

        return $fileId;
    }
}
