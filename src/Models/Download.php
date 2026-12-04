<?php

namespace Manggcen\ManggdbBackup\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Catatan setiap unduhan backup dari panel.
 *
 * @property int $id
 * @property int|null $backup_log_id
 * @property string $disk
 * @property string|null $file_name
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class Download extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'manggdb_backup_downloads';

    protected $guarded = ['id'];
}
