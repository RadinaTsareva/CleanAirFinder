<?php

namespace App\Repositories\Eloquent;

use App\DTOs\AirQuality\CityReference;
use App\Repositories\Contracts\CityRepository;
use Illuminate\Support\Facades\DB;

final class EloquentCityRepository implements CityRepository
{
    public function getBulgarianCities(): array
    {
        return DB::table('cities')
            ->where('country_code', 'BG')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn (object $city): CityReference => new CityReference((int) $city->id, $city->name))
            ->all();
    }
}
