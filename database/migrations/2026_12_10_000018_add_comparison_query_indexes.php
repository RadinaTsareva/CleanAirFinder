<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE INDEX CONCURRENTLY IF NOT EXISTS measurements_pm25_hourly_compare_idx
            ON measurements (source_file_id, measurement_date, start_at)
            INCLUDE (sampling_point_id, pollutant_id, measurement_value)
            WHERE aggregation_type = 'hour'
              AND quality_eligible = TRUE
              AND validity = 1
              AND verification = 1
              AND source_unit = 'ug.m-3'
              AND measurement_value IS NOT NULL
              AND end_at = start_at + INTERVAL '1 hour'
              AND start_at = date_trunc('hour', start_at)
            SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX CONCURRENTLY IF NOT EXISTS source_files_latest_processed_compare_idx
            ON source_files (dataset_id, filename, id DESC)
            WHERE status = 'processed'
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS source_files_latest_processed_compare_idx');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS measurements_pm25_hourly_compare_idx');
    }
};
