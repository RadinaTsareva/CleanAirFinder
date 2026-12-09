<?php

namespace App\Providers;

use App\Providers\AirQuality\Contracts\EeaAirQualityProvider;
use App\Providers\AirQuality\Contracts\ParquetMeasurementReader;
use App\Providers\AirQuality\Eea\EeaDownloadClient;
use App\Providers\AirQuality\Parquet\FlowParquetMeasurementReader;
use App\Providers\Archive\Contracts\ArchiveObjectStorage;
use App\Providers\Archive\LaravelFilesystemArchiveObjectStorage;
use App\Repositories\Contracts\ArchiveRepository;
use App\Repositories\Contracts\CityRepository;
use App\Repositories\Contracts\EeaIngestionRepository;
use App\Repositories\Contracts\MeasurementRepository;
use App\Repositories\Eloquent\EloquentArchiveRepository;
use App\Repositories\Eloquent\EloquentCityRepository;
use App\Repositories\Eloquent\EloquentEeaIngestionRepository;
use App\Repositories\Eloquent\EloquentMeasurementRepository;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(EeaAirQualityProvider::class, EeaDownloadClient::class);
        $this->app->bind(EeaIngestionRepository::class, EloquentEeaIngestionRepository::class);
        $this->app->bind(CityRepository::class, EloquentCityRepository::class);
        $this->app->bind(MeasurementRepository::class, EloquentMeasurementRepository::class);
        $this->app->bind(ParquetMeasurementReader::class, FlowParquetMeasurementReader::class);
        $this->app->bind(ArchiveRepository::class, EloquentArchiveRepository::class);
        $this->app->bind(ArchiveObjectStorage::class, LaravelFilesystemArchiveObjectStorage::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
