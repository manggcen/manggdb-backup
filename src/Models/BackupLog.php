<?php

namespace Manggcen\ManggdbBackup\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu baris per percobaan backup satu koneksi database.
 *
 * @property int $id
 * @property string $connection
 * @property string|null $database
 * @property string $trigger
 * @property string $status
 * @property string|null $dumper
 * @property string|null $file_name
 * @property int|null $file_size
 * @property string|null $checksum
 * @property bool $encrypted
 * @property array<string, string>|null $disks
 * @property string|null $message
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $finished_at
 * @property float|null $duration_seconds
 * @property \Illuminate\Support\Carbon|null $verified_at
 * @property bool|null $verify_passed
 * @property string|null $verify_message
 */
class BackupLog extends Model
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';

    public const TRIGGER_SCHEDULED = 'scheduled';
    public const TRIGGER_COMMAND = 'command';
    public const TRIGGER_MANUAL = 'manual';

    protected $table = 'manggdb_backup_logs';

    protected $guarded = ['id'];

    protected $casts = [
        'file_size' => 'integer',
        'encrypted' => 'boolean',
        'disks' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'duration_seconds' => 'float',
        'verified_at' => 'datetime',
        'verify_passed' => 'boolean',
    ];

    public function isSuccessful(): bool
    {
        return $this->status === self::STATUS_SUCCESS;
    }
}
