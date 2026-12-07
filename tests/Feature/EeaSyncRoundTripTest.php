<?php

namespace Tests\Feature;

use App\Services\AirQuality\Eea\SyncEeaAirQualityService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\EeaDatabaseTestCase;

class EeaSyncRoundTripTest extends EeaDatabaseTestCase
{
    public function test_it_discovers_downloads_archives_imports_and_skips_an_unchanged_e1a_file(): void
    {
        config([
            'services.eea.base_url' => 'https://eea.test',
            'services.eea.download_host_suffix' => 'blob.core.windows.net',
        ]);
        Http::preventStrayRequests();
        Storage::fake('local');

        $downloadUrl = 'https://airquality-p-e1a.blob.core.windows.net/files/SPO-BG0075A_06001_100.parquet';
        $fixturePath = base_path('tests/Fixtures/eea_pm25_e1a.parquet');
        $fixtureContents = file_get_contents($fixturePath);
        $fixtureSize = filesize($fixturePath);
        $fixtureHash = hash_file('sha256', $fixturePath);

        Http::fake(function (Request $request) use ($downloadUrl, $fixtureContents, $fixtureSize) {
            if ($request->method() === 'POST' && $request->url() === 'https://eea.test/ParquetFile/urls') {
                $responseBody = $request['cities'] === ['Varna']
                    ? "ParquetFileUrl\n{$downloadUrl}\n"
                    : "ParquetFileUrl\n";

                return Http::response($responseBody, 200);
            }

            if ($request->method() === 'HEAD' && $request->url() === $downloadUrl) {
                return Http::response('', 200, [
                    'ETag' => '"fixture-v1"',
                    'Last-Modified' => 'Tue, 01 Dec 2026 10:00:00 GMT',
                    'Content-Length' => (string) $fixtureSize,
                ]);
            }

            if ($request->method() === 'GET' && $request->url() === $downloadUrl) {
                return Http::response($fixtureContents, 200);
            }

            return Http::response('Unexpected test request', 500);
        });

        $service = app(SyncEeaAirQualityService::class);
        $firstRun = $service->sync('e1a');

        $this->assertTrue($firstRun->succeeded());
        $this->assertSame(17, $firstRun->citiesChecked);
        $this->assertSame(1, $firstRun->filesDiscovered);
        $this->assertSame(1, $firstRun->filesDownloaded);
        $this->assertSame(0, $firstRun->filesUnchanged);
        $this->assertSame(3, $firstRun->rowsSeen);
        $this->assertSame(3, $firstRun->rowsStored);
        $this->assertSame(2, $firstRun->rowsRejected);
        $this->assertSame([], $firstRun->errors);

        $sourceFile = DB::table('source_files')->first();
        $this->assertSame('SPO-BG0075A_06001_100.parquet', $sourceFile->filename);
        $this->assertSame($fixtureHash, $sourceFile->sha256);
        $this->assertSame('"fixture-v1"', $sourceFile->remote_etag);
        $this->assertSame($fixtureSize, (int) $sourceFile->file_size_bytes);
        $this->assertSame('processed', $sourceFile->status);
        $this->assertSame(3, (int) $sourceFile->rows_seen);
        $this->assertSame(3, (int) $sourceFile->rows_stored);
        $this->assertSame(2, (int) $sourceFile->rows_rejected);
        $this->assertSame($fixtureContents, Storage::disk('local')->get($sourceFile->archive_uri));

        $rows = DB::table('measurements')->orderBy('source_row_index')->get();
        $this->assertCount(3, $rows);
        $this->assertSame([true, false, false], $rows->pluck('quality_eligible')->map(fn ($value): bool => (bool) $value)->all());
        $this->assertSame([1, -1, 1], $rows->pluck('validity')->map(fn ($value): int => (int) $value)->all());
        $this->assertSame([1, 1, 3], $rows->pluck('verification')->map(fn ($value): int => (int) $value)->all());

        $secondRun = $service->sync('e1a');

        $this->assertTrue($secondRun->succeeded());
        $this->assertSame(1, $secondRun->filesDiscovered);
        $this->assertSame(0, $secondRun->filesDownloaded);
        $this->assertSame(1, $secondRun->filesUnchanged);
        $this->assertSame(0, $secondRun->rowsSeen);
        $this->assertSame(1, DB::table('source_files')->count());
        $this->assertSame(3, DB::table('measurements')->count());
        Http::assertSentCount(37);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === $downloadUrl);
    }
}
