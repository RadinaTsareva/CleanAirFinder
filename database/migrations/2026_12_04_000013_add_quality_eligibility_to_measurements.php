<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('measurements', function (Blueprint $table) {
            $table->boolean('quality_eligible')->default(false)->index();
            $table->unique(['source_file_id', 'source_row_index'], 'measurements_source_file_row_unique');
        });
    }

    public function down(): void
    {
        Schema::table('measurements', function (Blueprint $table) {
            $table->dropUnique('measurements_source_file_row_unique');
            $table->dropIndex(['quality_eligible']);
            $table->dropColumn('quality_eligible');
        });
    }
};
