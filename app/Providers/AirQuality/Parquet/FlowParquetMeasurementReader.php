<?php

namespace App\Providers\AirQuality\Parquet;

use App\Providers\AirQuality\Contracts\ParquetMeasurementReader;
use Flow\Parquet\Reader;
use Generator;
use RuntimeException;

final class FlowParquetMeasurementReader implements ParquetMeasurementReader
{
    private const REQUIRED_COLUMNS = [
        'Samplingpoint', 'Pollutant', 'Start', 'End', 'Value', 'Unit',
        'AggType', 'Validity', 'Verification', 'ResultTime', 'DataCapture',
        'FkObservationLog',
    ];

    public function readRows(string $path): Generator
    {
        $file = (new Reader)->read($path);
        $availableColumns = array_map(fn ($column): string => $column->name(), $file->schema()->columnsFlat());
        $missingColumns = array_diff(self::REQUIRED_COLUMNS, $availableColumns);

        if ($missingColumns !== []) {
            throw new RuntimeException('Parquet source file is missing required EEA columns: '.implode(', ', $missingColumns));
        }

        foreach ($file->values(self::REQUIRED_COLUMNS) as $row) {
            yield $row;
        }
    }
}
