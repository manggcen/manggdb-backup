<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manggdb_backup_logs', function (Blueprint $table) {
            $table->timestamp('verified_at')->nullable()->after('duration_seconds');
            $table->boolean('verify_passed')->nullable()->after('verified_at');
            $table->text('verify_message')->nullable()->after('verify_passed');
        });
    }

    public function down(): void
    {
        Schema::table('manggdb_backup_logs', function (Blueprint $table) {
            $table->dropColumn(['verified_at', 'verify_passed', 'verify_message']);
        });
    }
};
