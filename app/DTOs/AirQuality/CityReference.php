<?php

namespace App\DTOs\AirQuality;

final readonly class CityReference
{
    public function __construct(
        public int $id,
        public string $name,
    ) {}
}
