<?php

namespace App\Repositories\Eloquent;

use App\DTOs\AirQuality\Eea\MeasurementRecord;
use App\DTOs\AirQuality\StationDailyValue;
use App\Repositories\Contracts\MeasurementRepository;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

final class EloquentMeasurementRepository implements MeasurementRepository
{
    private const E2A_MINIMUM_VALID_HOURS_PER_DAY = 18;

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

    public function getStationDailyValues(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $latestProcessedFiles = DB::table('source_files as latest_file')
            ->join('air_quality_datasets as latest_dataset', 'latest_dataset.id', '=', 'latest_file.dataset_id')
            ->join('air_quality_sources as latest_source', 'latest_source.id', '=', 'latest_dataset.source_id')
            ->selectRaw('MAX(latest_file.id)')
            ->where('latest_source.code', 'eea')
            ->where('latest_dataset.code', 'e1a')
            ->where('latest_file.status', 'processed')
            ->groupBy('latest_file.dataset_id', 'latest_file.filename');

        $e1aValues = DB::table('measurements')
            ->join('sampling_points', 'sampling_points.id', '=', 'measurements.sampling_point_id')
            ->leftJoin('air_quality_stations', 'air_quality_stations.id', '=', 'sampling_points.station_id')
            ->join('source_files', 'source_files.id', '=', 'measurements.source_file_id')
            ->join('air_quality_datasets', 'air_quality_datasets.id', '=', 'source_files.dataset_id')
            ->join('air_quality_sources', 'air_quality_sources.id', '=', 'air_quality_datasets.source_id')
            ->join('dataset_pollutants', function ($join): void {
                $join->on('dataset_pollutants.dataset_id', '=', 'air_quality_datasets.id')
                    ->on('dataset_pollutants.pollutant_id', '=', 'measurements.pollutant_id')
                    ->where('dataset_pollutants.request_code', '=', 'PM2.5');
            })
            ->join('pollutants', 'pollutants.id', '=', 'measurements.pollutant_id')
            ->where('air_quality_sources.code', 'eea')
            ->where('air_quality_datasets.code', 'e1a')
            ->where('source_files.measurements_available', true)
            ->where('pollutants.code', 'PM2.5')
            ->whereIn('measurements.source_file_id', $latestProcessedFiles)
            ->where('measurements.quality_eligible', true)
            ->where('measurements.validity', 1)
            ->where('measurements.verification', 1)
            ->where('measurements.source_unit', 'ug.m-3')
            ->whereNotNull('measurements.measurement_date')
            ->whereNotNull('measurements.measurement_value')
            ->whereNotNull('sampling_points.city_id')
            ->whereBetween('measurements.measurement_date', [
                $from->format('Y-m-d'),
                $to->format('Y-m-d'),
            ])
            ->select([
                'sampling_points.city_id',
                'air_quality_stations.station_area',
                'measurements.measurement_date',
            ])
            ->selectRaw('COALESCE(air_quality_stations.id, sampling_points.id) as observation_unit_id')
            ->selectRaw('AVG(measurements.measurement_value) as daily_value')
            ->groupByRaw('sampling_points.city_id, measurements.measurement_date, COALESCE(air_quality_stations.id, sampling_points.id), air_quality_stations.station_area')
            ->orderBy('sampling_points.city_id')
            ->orderBy('measurements.measurement_date')
            ->get()
            ->map(static fn (object $row): StationDailyValue => new StationDailyValue(
                cityId: (int) $row->city_id,
                observationUnitId: (int) $row->observation_unit_id,
                stationArea: $row->station_area === null ? null : strtolower((string) $row->station_area),
                date: $row->measurement_date,
                value: (float) $row->daily_value,
            ))
            ->all();

        $latestProcessedE2aFiles = DB::table('source_files as latest_file')
            ->join('air_quality_datasets as latest_dataset', 'latest_dataset.id', '=', 'latest_file.dataset_id')
            ->join('air_quality_sources as latest_source', 'latest_source.id', '=', 'latest_dataset.source_id')
            ->selectRaw('MAX(latest_file.id)')
            ->where('latest_source.code', 'eea')
            ->where('latest_dataset.code', 'e2a')
            ->where('latest_file.status', 'processed')
            ->groupBy('latest_file.dataset_id', 'latest_file.filename');

        $hourlyObservations = DB::table('measurements')
            ->join('sampling_points', 'sampling_points.id', '=', 'measurements.sampling_point_id')
            ->leftJoin('air_quality_stations', 'air_quality_stations.id', '=', 'sampling_points.station_id')
            ->join('source_files', 'source_files.id', '=', 'measurements.source_file_id')
            ->join('air_quality_datasets', 'air_quality_datasets.id', '=', 'source_files.dataset_id')
            ->join('air_quality_sources', 'air_quality_sources.id', '=', 'air_quality_datasets.source_id')
            ->join('dataset_pollutants', function ($join): void {
                $join->on('dataset_pollutants.dataset_id', '=', 'air_quality_datasets.id')
                    ->on('dataset_pollutants.pollutant_id', '=', 'measurements.pollutant_id')
                    ->where('dataset_pollutants.request_code', '=', 'PM2.5');
            })
            ->join('pollutants', 'pollutants.id', '=', 'measurements.pollutant_id')
            ->where('air_quality_sources.code', 'eea')
            ->where('air_quality_datasets.code', 'e2a')
            ->where('source_files.measurements_available', true)
            ->where('pollutants.code', 'PM2.5')
            ->whereIn('measurements.source_file_id', $latestProcessedE2aFiles)
            ->where('measurements.aggregation_type', 'hour')
            ->where('measurements.quality_eligible', true)
            ->where('measurements.validity', 1)
            ->where('measurements.verification', 1)
            ->where('measurements.source_unit', 'ug.m-3')
            ->whereNotNull('measurements.measurement_date')
            ->whereNotNull('measurements.measurement_value')
            ->whereNotNull('measurements.start_at')
            ->whereNotNull('measurements.end_at')
            ->whereRaw("measurements.end_at = measurements.start_at + INTERVAL '1 hour'")
            ->whereRaw("measurements.start_at = date_trunc('hour', measurements.start_at)")
            ->whereNotNull('sampling_points.city_id')
            ->whereBetween('measurements.measurement_date', [
                $from->format('Y-m-d'),
                $to->format('Y-m-d'),
            ])
            ->select([
                'sampling_points.city_id',
                'air_quality_stations.station_area',
                'measurements.measurement_date',
                'measurements.start_at',
            ])
            ->selectRaw('COALESCE(air_quality_stations.id, sampling_points.id) as observation_unit_id')
            ->selectRaw('AVG(measurements.measurement_value) as hourly_value')
            ->groupByRaw('sampling_points.city_id, measurements.measurement_date, measurements.start_at, COALESCE(air_quality_stations.id, sampling_points.id), air_quality_stations.station_area');

        $e2aValues = DB::query()
            ->fromSub($hourlyObservations, 'hourly_observations')
            ->select([
                'city_id',
                'station_area',
                'measurement_date',
                'observation_unit_id',
            ])
            ->selectRaw('AVG(hourly_value) as daily_value')
            ->groupBy('city_id', 'station_area', 'measurement_date', 'observation_unit_id')
            ->havingRaw('COUNT(*) >= ?', [self::E2A_MINIMUM_VALID_HOURS_PER_DAY])
            ->orderBy('city_id')
            ->orderBy('measurement_date')
            ->get()
            ->map(static fn (object $row): StationDailyValue => new StationDailyValue(
                cityId: (int) $row->city_id,
                observationUnitId: (int) $row->observation_unit_id,
                stationArea: $row->station_area === null ? null : strtolower((string) $row->station_area),
                date: $row->measurement_date,
                value: (float) $row->daily_value,
                datasetCode: 'e2a',
            ))
            ->all();

        return [...$e1aValues, ...$e2aValues];
    }
}
