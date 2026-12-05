<?php

namespace App\Http\Controllers;

use App\Http\Requests\CompareAirQualityRequest;
use App\Services\AirQuality\CalculateHistoricalComparisonService;
use DateTimeImmutable;
use Illuminate\Http\Response;

class CompareAirQualityController extends Controller
{
    public function __invoke(
        CompareAirQualityRequest $request,
        CalculateHistoricalComparisonService $comparisonService,
    ): Response {
        $validated = $request->validated();
        $from = new DateTimeImmutable($validated['from']);
        $to = new DateTimeImmutable($validated['to']);

        return response()->view('home', [
            'comparison' => $comparisonService->calculate($from, $to),
            'from' => $validated['from'],
            'to' => $validated['to'],
        ])->header('Cache-Control', 'no-store');
    }
}
