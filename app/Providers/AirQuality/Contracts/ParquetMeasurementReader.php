<?php

namespace App\Providers\AirQuality\Contracts;

use Generator;

interface ParquetMeasurementReader
{
    /** @return Generator<int, array<string, mixed>> */
    public function readRows(string $path): Generator;
}
