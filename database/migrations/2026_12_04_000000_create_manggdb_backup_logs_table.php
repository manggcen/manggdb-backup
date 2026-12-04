<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('manggdb_backup_logs', function (Blueprint $table) {
            $table->id();
            $table->string('connection', 100);
            $table->string('database')->nullable();
            $table->string('trigger', 20);
            $table->string('status', 20);
            $table->string('dumper')->nullable();
            $table->string('file_name')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->string('checksum', 64)->nullable();
            $table->boolean('encrypted')->default(false);
            $table->json('disks')->nullable();
            $table->text('message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->decimal('duration_seconds', 10, 2)->nullable();
            $table->timestamps();

            $table->index(['connection', 'status', 'started_at']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manggdb_backup_logs');
    }
};
