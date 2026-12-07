<?php

namespace Tests\Unit;

use App\Providers\AirQuality\Eea\EeaDownloadClient;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class EeaDownloadClientTest extends TestCase
{
    private string $downloadUrl;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.eea.base_url' => 'https://eea.test']);
        $this->downloadUrl = 'https://airquality-p-e1a.blob.core.windows.net/files/SPO-BG0075A_06001_100.parquet';
    }

    public function test_it_extracts_parquet_urls_from_the_eea_response(): void
    {
        Http::fake([
            'eea.test/ParquetFile/urls' => Http::response(
                "\u{FEFF}ParquetFileUrl\n{$this->downloadUrl}\n{$this->downloadUrl}\n",
            ),
        ]);

        $urls = app(EeaDownloadClient::class)->discoverParquetUrls('Varna', 2);

        $this->assertSame([$this->downloadUrl], $urls);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://eea.test/ParquetFile/urls'
            && $request->method() === 'POST'
            && $request['countries'] === ['BG']
            && $request['cities'] === ['Varna']
            && $request['pollutants'] === ['PM2.5']
            && $request['dataset'] === 2
            && $request['source'] === 'API'
            && $request['compress'] === true);
    }

    public function test_it_retries_transient_api_failures_then_returns_the_discovered_urls(): void
    {
        Http::fake([
            'eea.test/ParquetFile/urls' => Http::sequence()
                ->push('rate limited', 429)
                ->push('temporarily unavailable', 503)
                ->push("ParquetFileUrl\n{$this->downloadUrl}\n", 200),
        ]);

        $urls = app(EeaDownloadClient::class)->discoverParquetUrls('Varna', 2);

        $this->assertSame([$this->downloadUrl], $urls);
        Http::assertSentCount(3);
    }

    public function test_it_retries_a_connection_failure_before_a_successful_response(): void
    {
        Http::fake([
            'eea.test/ParquetFile/urls' => Http::sequence()
                ->pushFailedConnection('temporary connection reset')
                ->push("ParquetFileUrl\n{$this->downloadUrl}\n", 200),
        ]);

        $urls = app(EeaDownloadClient::class)->discoverParquetUrls('Varna', 2);

        $this->assertSame([$this->downloadUrl], $urls);
        Http::assertSentCount(2);
    }

    public function test_it_throws_when_the_discovery_endpoint_returns_a_terminal_http_error(): void
    {
        Http::fake(['eea.test/ParquetFile/urls' => Http::response('unavailable', 500)]);

        $this->expectException(RequestException::class);

        app(EeaDownloadClient::class)->discoverParquetUrls('Varna', 2);
    }

    public function test_it_reads_remote_etag_last_modified_and_file_size(): void
    {
        Http::fake([
            'airquality-p-e1a.blob.core.windows.net/*' => Http::response('', 200, [
                'ETag' => '"v1"',
                'Last-Modified' => 'Tue, 01 Dec 2026 10:00:00 GMT',
                'Content-Length' => '2048',
            ]),
        ]);

        $metadata = app(EeaDownloadClient::class)->remoteMetadata($this->downloadUrl);

        $this->assertSame('"v1"', $metadata->etag);
        $this->assertSame('Tue, 01 Dec 2026 10:00:00 GMT', $metadata->lastModified);
        $this->assertSame(2048, $metadata->contentLength);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'HEAD'
            && $request->url() === $this->downloadUrl);
    }

    public function test_it_treats_unavailable_or_malformed_remote_metadata_as_unknown(): void
    {
        Http::fakeSequence()
            ->push('', 404)
            ->push('', 200, [
                'ETag' => '"v2"',
                'Last-Modified' => 'not-a-date',
                'Content-Length' => 'unknown',
            ]);

        $client = app(EeaDownloadClient::class);
        $notFound = $client->remoteMetadata($this->downloadUrl);
        $malformed = $client->remoteMetadata($this->downloadUrl);

        $this->assertNull($notFound->etag);
        $this->assertNull($notFound->lastModified);
        $this->assertNull($notFound->contentLength);
        $this->assertSame('"v2"', $malformed->etag);
        $this->assertSame('not-a-date', $malformed->lastModified);
        $this->assertNull($malformed->contentLength);
    }

    public function test_it_streams_the_downloaded_file_to_the_requested_temporary_path(): void
    {
        $contents = 'PAR1fixture-bytesPAR1';
        $temporaryPath = tempnam(sys_get_temp_dir(), 'eea-download-');
        $this->assertNotFalse($temporaryPath);

        Http::fake([
            'airquality-p-e1a.blob.core.windows.net/*' => Http::response($contents, 200),
        ]);

        try {
            app(EeaDownloadClient::class)->downloadTo($this->downloadUrl, $temporaryPath);

            $this->assertSame($contents, file_get_contents($temporaryPath));
            Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
                && $request->url() === $this->downloadUrl);
        } finally {
            unlink($temporaryPath);
        }
    }

    public function test_it_throws_a_clear_error_when_a_download_fails(): void
    {
        Http::fake([
            'airquality-p-e1a.blob.core.windows.net/*' => Http::response('not found', 404),
        ]);

        $temporaryPath = tempnam(sys_get_temp_dir(), 'eea-download-failure-');
        $this->assertNotFalse($temporaryPath);

        try {
            app(EeaDownloadClient::class)->downloadTo($this->downloadUrl, $temporaryPath);
            $this->fail('The provider should reject a non-success download response.');
        } catch (RuntimeException $exception) {
            $this->assertSame('EEA file download failed with HTTP status 404.', $exception->getMessage());
        } finally {
            unlink($temporaryPath);
        }
    }
}
