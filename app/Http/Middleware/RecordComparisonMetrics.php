<?php

namespace App\Http\Middleware;

use App\DTOs\AirQuality\Comparison\AirQualityComparison;
use App\DTOs\AirQuality\Comparison\CityComparisonResult;
use App\DTOs\AirQuality\Comparison\CityComparisonRow;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response as IlluminateResponse;
use Illuminate\View\View;
use Sentry\Unit;
use Symfony\Component\HttpFoundation\Response;

final class RecordComparisonMetrics
{
    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = hrtime(true);
        $statusCode = 500;
        $response = null;

        try {
            $response = $next($request);
            $statusCode = $response->getStatusCode();

            return $response;
        } finally {
            $metrics = \Sentry\traceMetrics();
            $attributes = ['http.status_code' => $statusCode];
            $durationMilliseconds = (hrtime(true) - $startedAt) / 1_000_000;

            $metrics->count('air_quality.compare.requests', 1, $attributes);
            $metrics->distribution(
                'air_quality.compare.duration',
                $durationMilliseconds,
                $attributes,
                Unit::millisecond(),
            );

            $comparison = $this->comparisonFromResponse($response);

            if ($comparison !== null) {
                $metrics->gauge(
                    'air_quality.compare.cities_with_measurements',
                    $this->countCitiesWithMeasurements($comparison),
                    $attributes,
                );
            }
        }
    }

    private function comparisonFromResponse(?Response $response): ?AirQualityComparison
    {
        if (! $response instanceof IlluminateResponse) {
            return null;
        }

        $view = $response->getOriginalContent();

        if (! $view instanceof View) {
            return null;
        }

        $comparison = $view->getData()['comparison'] ?? null;

        return $comparison instanceof AirQualityComparison ? $comparison : null;
    }

    private function countCitiesWithMeasurements(AirQualityComparison $comparison): int
    {
        $count = 0;

        foreach ($comparison->cityRows as $cityRow) {
            if ($this->cityHasMeasurements($cityRow)) {
                $count++;
            }
        }

        return $count;
    }

    private function cityHasMeasurements(CityComparisonRow $cityRow): bool
    {
        foreach ($cityRow->scenarioResults as $result) {
            if ($result instanceof CityComparisonResult && $result->hasData()) {
                return true;
            }
        }

        return false;
    }
}
