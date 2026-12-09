<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('archive_runs', function (Blueprint $table) {
            $table->id();
            $table->string('status')->index();
            $table->date('cutoff_date');
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('files_considered')->default(0);
            $table->unsignedInteger('files_archived')->default(0);
            $table->unsignedInteger('files_failed')->default(0);
            $table->unsignedBigInteger('bytes_archived')->default(0);
            $table->jsonb('details')->nullable();
            $table->text('error_summary')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('archive_runs');
    }
};
