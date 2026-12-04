<?php

namespace App\Repositories\Eloquent;

use App\DTOs\AirQuality\Eea\MeasurementRecord;
use App\Repositories\Contracts\MeasurementRepository;
use Illuminate\Support\Facades\DB;

final class EloquentMeasurementRepository implements MeasurementRepository
{
    public function upsertSourceFileRows(int $sourceFileId, array $records): void
    {
        if ($records === []) {
            return;
        }

        $now = now();
        $rows = array_map(
            fn (MeasurementRecord $record): array => [
                ...$record->toDatabaseRow($sourceFileId),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            $records,
        );

        DB::table('measurements')->upsert(
            $rows,
            ['source_file_id', 'source_row_index'],
            [
                'sampling_point_id',
                'pollutant_id',
                'source_sampling_point',
                'source_pollutant_code',
                'source_record_id',
                'source_start',
                'source_end',
                'start_at',
                'end_at',
                'measurement_date',
                'measurement_value',
                'source_value',
                'source_unit',
                'aggregation_type',
                'validity',
                'verification',
                'quality_eligible',
                'result_time',
                'data_capture',
                'raw_payload',
                'updated_at',
            ],
        );
    }
}
