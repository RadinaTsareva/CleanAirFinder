<?php

namespace App\Repositories\Contracts;

use App\DTOs\AirQuality\CityReference;

interface CityRepository
{
    /** @return list<CityReference> */
    public function getBulgarianCities(): array;
}
