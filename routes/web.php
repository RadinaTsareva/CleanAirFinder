<?php

use App\Http\Controllers\CompareAirQualityController;
use App\Http\Controllers\HomeController;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');
Route::get('/compare', CompareAirQualityController::class)->name('comparison');
