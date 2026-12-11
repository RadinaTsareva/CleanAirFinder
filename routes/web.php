<?php

use App\Http\Controllers\CompareAirQualityController;
use App\Http\Controllers\HomeController;
use App\Http\Middleware\RecordComparisonMetrics;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');
Route::get('/compare', CompareAirQualityController::class)
    ->middleware(RecordComparisonMetrics::class)
    ->name('comparison');
