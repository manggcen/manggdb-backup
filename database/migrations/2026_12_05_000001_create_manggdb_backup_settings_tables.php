<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('manggdb_backup_settings', function (Blueprint $table) {
            $table->string('key', 100)->primary();
            $table->longText('value')->nullable();
            $table->timestamps();
        });

        Schema::create('manggdb_backup_downloads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backup_log_id')->nullable();
            $table->string('disk', 100);
            $table->string('file_name')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manggdb_backup_downloads');
        Schema::dropIfExists('manggdb_backup_settings');
    }
};
