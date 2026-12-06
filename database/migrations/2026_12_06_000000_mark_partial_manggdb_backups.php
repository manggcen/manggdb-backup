<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * v0.3.0 mencatat backup yang tersimpan di sebagian tujuan sebagai "failed". Sejak v0.3.1
 * statusnya "partial": filenya bisa diunduh, dan tujuan yang gagal disusulkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('manggdb_backup_logs')
            ->where('status', 'failed')
            ->whereNotNull('disks')
            ->orderBy('id')
            ->chunkById(500, function ($rows) {
                $ids = $rows->filter(fn ($row) => ! empty(json_decode((string) $row->disks, true)))->pluck('id');
                if ($ids->isNotEmpty()) {
                    DB::table('manggdb_backup_logs')->whereIn('id', $ids)->update(['status' => 'partial']);
                }
            });
    }

    public function down(): void
    {
        DB::table('manggdb_backup_logs')->where('status', 'partial')->update(['status' => 'failed']);
    }
};
