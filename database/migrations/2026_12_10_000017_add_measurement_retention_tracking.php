<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('source_files', function (Blueprint $table): void {
            $table->boolean('measurements_available')->default(true);
            $table->timestamp('measurements_purged_at')->nullable();
            $table->date('measurements_purged_before')->nullable();
            $table->unsignedBigInteger('measurements_purged_count')->default(0);
            $table->timestamp('measurements_restored_at')->nullable();
        });

        Schema::table('archive_runs', function (Blueprint $table): void {
            $table->unsignedBigInteger('measurement_rows_deleted')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('archive_runs', function (Blueprint $table): void {
            $table->dropColumn('measurement_rows_deleted');
        });

        Schema::table('source_files', function (Blueprint $table): void {
            $table->dropColumn([
                'measurements_available',
                'measurements_purged_at',
                'measurements_purged_before',
                'measurements_purged_count',
                'measurements_restored_at',
            ]);
        });
    }
};
