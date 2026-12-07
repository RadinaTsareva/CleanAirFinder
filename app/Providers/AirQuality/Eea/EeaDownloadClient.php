<?php

namespace App\Providers\AirQuality\Eea;

use App\DTOs\AirQuality\Eea\RemoteFileMetadata;
use App\Providers\AirQuality\Contracts\EeaAirQualityProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class EeaDownloadClient implements EeaAirQualityProvider
{
    private const RETRY_ATTEMPTS = 3;

    private const RETRY_DELAY_MILLISECONDS = 500;

    public function discoverParquetUrls(string $city, int $datasetId): array
    {
        $response = $this->request()
            ->accept('text/plain')
            ->post($this->endpoint('ParquetFile/urls'), [
                'countries' => [config('services.eea.country_code')],
                'cities' => [$city],
                'pollutants' => [config('services.eea.pollutant')],
                'dataset' => $datasetId,
                'source' => 'API',
                'method' => null,
                'email' => null,
                'compress' => true,
            ])
            ->throw();

        preg_match_all('~https?://[^\s,"\']+~', $response->body(), $matches);

        return collect($matches[0] ?? [])
            ->map(fn (string $url) => rtrim($url, ';)'))
            ->unique()
            ->values()
            ->all();
    }

    public function remoteMetadata(string $url): RemoteFileMetadata
    {
        $response = $this->request()->head($url);

        if (! $response->successful()) {
            return new RemoteFileMetadata;
        }

        $contentLength = $response->header('Content-Length');

        return new RemoteFileMetadata(
            $response->header('ETag'),
            $response->header('Last-Modified'),
            is_numeric($contentLength) ? (int) $contentLength : null,
        );
    }

    public function downloadTo(string $url, string $temporaryPath): void
    {
        $response = $this->request(180)
            ->withOptions(['sink' => $temporaryPath])
            ->get($url);

        if (! $response->successful()) {
            throw new RuntimeException('EEA file download failed with HTTP status '.$response->status().'.');
        }
    }

    private function endpoint(string $path): string
    {
        return rtrim(config('services.eea.base_url'), '/').'/'.ltrim($path, '/');
    }

    private function request(int $timeout = 30): PendingRequest
    {
        return Http::timeout($timeout)
            ->connectTimeout(10)
            ->retry(
                self::RETRY_ATTEMPTS,
                self::RETRY_DELAY_MILLISECONDS,
                static function (Throwable $exception): bool {
                    if ($exception instanceof ConnectionException) {
                        return true;
                    }

                    if (! $exception instanceof RequestException) {
                        return false;
                    }

                    return $exception->response->serverError()
                        || in_array($exception->response->status(), [408, 429], true);
                },
                false,
            )
            ->withUserAgent('CleanAirFinder/0.1 (EEA data ingestion)');
    }
}
