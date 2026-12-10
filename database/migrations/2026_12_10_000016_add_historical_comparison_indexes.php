<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('measurements', function (Blueprint $table): void {
            $table->index(
                ['source_file_id', 'measurement_date', 'start_at'],
                'measurements_file_date_start_idx',
            );
        });

        Schema::table('source_files', function (Blueprint $table): void {
            $table->index(
                ['dataset_id', 'status', 'filename', 'id'],
                'source_files_dataset_status_name_id_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::table('source_files', function (Blueprint $table): void {
            $table->dropIndex('source_files_dataset_status_name_id_idx');
        });

        Schema::table('measurements', function (Blueprint $table): void {
            $table->dropIndex('measurements_file_date_start_idx');
        });
    }
};
