<?php

namespace Manggcen\ManggdbBackup\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Manggcen\ManggdbBackup\BackupScheduler;
use Manggcen\ManggdbBackup\Support\Settings;

/**
 * Pengganti cron untuk hosting: dipanggil layanan cron luar. Respons dikirim dulu, backup
 * berjalan setelahnya (supaya pemanggil tidak kena timeout), dengan kunci flock yang sama.
 */
class TriggerController
{
    public function __invoke(Request $request, string $token, Settings $settings, BackupScheduler $scheduler): JsonResponse
    {
        $expected = (string) config('manggdb-backup.trigger.token');

        if (strlen($expected) < 32 || ! hash_equals($expected, $token)) {
            abort(404);
        }

        $settings->apply();

        if ($request->boolean('wait')) {
            @set_time_limit(0);
            $logs = $scheduler->tick();

            return response()->json([
                'status' => $logs === null ? ($scheduler->lockError ? 'error' : 'busy') : 'done',
                'message' => $scheduler->lockError,
                'backups' => array_map(fn ($log) => [
                    'connection' => $log->connection,
                    'status' => $log->status,
                    'message' => $log->message,
                ], $logs ?? []),
            ]);
        }

        app()->terminating(function () use ($scheduler) {
            @ignore_user_abort(true);
            @set_time_limit(0);
            $scheduler->tick();
        });

        return response()->json(['status' => 'accepted'], 202);
    }
}
