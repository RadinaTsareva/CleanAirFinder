<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('source_files', function (Blueprint $table) {
            $table->string('archive_status')->default('pending')->index();
            $table->text('remote_archive_uri')->nullable();
            $table->timestamp('archive_verified_at')->nullable();
            $table->unsignedInteger('archive_attempts')->default(0);
            $table->text('archive_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('source_files', function (Blueprint $table) {
            $table->dropIndex(['archive_status']);
            $table->dropColumn([
                'archive_status',
                'remote_archive_uri',
                'archive_verified_at',
                'archive_attempts',
                'archive_error',
            ]);
        });
    }
};
