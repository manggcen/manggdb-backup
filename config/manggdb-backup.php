<?php

use Illuminate\Support\Str;

// Nilai berisi daftar di .env dipisah koma, mis. MANGGDB_BACKUP_DISKS=s3,local
$list = static fn ($value): array => array_values(array_filter(
    array_map('trim', explode(',', (string) $value)),
    static fn (string $item): bool => $item !== '',
));

$name = (string) env('MANGGDB_BACKUP_NAME', env('APP_NAME', 'laravel'));

return [

    // Nama aplikasi untuk judul email notifikasi.
    'name' => $name,

    // Koneksi di config/database.php yang dibackup. Didukung: mysql, mariadb, pgsql.
    'connections' => $list(env('MANGGDB_BACKUP_CONNECTIONS', env('DB_CONNECTION', 'mysql'))),

    // Disk di config/filesystems.php tujuan simpan. Bisa lebih dari satu.
    'disks' => $list(env('MANGGDB_BACKUP_DISKS', 'local')),

    // Folder di setiap disk. File disimpan di {path}/{koneksi}/{tanggal}_{database}.sql.gz[.zip].
    // Sebaiknya diisi tetap di .env: kalau mengikuti APP_NAME lalu nama aplikasi diganti,
    // backup baru pindah folder dan backup lama tidak ikut dibersihkan.
    'path' => env('MANGGDB_BACKUP_PATH', 'manggdb-backups/'.Str::slug($name)),

    // Bila diisi, backup dibungkus zip AES-256 (bisa dibuka 7-Zip dengan password ini).
    // Simpan password ini di tempat lain juga: tanpa password, backup tidak bisa dibuka.
    'password' => env('MANGGDB_BACKUP_PASSWORD'),

    // Level gzip 1 (cepat) - 9 (paling kecil).
    'compression_level' => (int) env('MANGGDB_BACKUP_COMPRESSION_LEVEL', 6),

    // Tabel yang tidak ikut dibackup sama sekali.
    'exclude_tables' => $list(env('MANGGDB_BACKUP_EXCLUDE_TABLES', '')),

    // Tabel yang hanya dibackup strukturnya, tanpa isi.
    'schema_only_tables' => $list(env('MANGGDB_BACKUP_SCHEMA_ONLY_TABLES', 'sessions,cache,cache_locks')),

    'schedule' => [
        // Daftarkan `manggdb-backup:tick` tiap menit ke scheduler Laravel. Butuh cron
        // `* * * * * php artisan schedule:run`.
        'enabled' => (bool) env('MANGGDB_BACKUP_SCHEDULE', true),

        // Jam backup harian (HH:MM, zona waktu aplikasi), bisa lebih dari satu: 02:00,13:00.
        // Kalau server mati saat jamnya, backup jalan begitu server menyala lagi.
        'times' => $list(env('MANGGDB_BACKUP_DAILY_AT', '02:00')),

        // Jeda sebelum backup terjadwal yang gagal dicoba lagi.
        'retry_after_minutes' => (int) env('MANGGDB_BACKUP_RETRY_AFTER', 60),
    ],

    'retention' => [
        // Hapus backup lama otomatis setelah backup berhasil.
        'enabled' => (bool) env('MANGGDB_BACKUP_CLEANUP', true),
        // Semua backup disimpan selama N hari terakhir.
        'keep_all_days' => (int) env('MANGGDB_BACKUP_KEEP_ALL_DAYS', 7),
        // Setelah itu, 1 backup per hari selama N hari.
        'keep_daily_days' => (int) env('MANGGDB_BACKUP_KEEP_DAILY_DAYS', 16),
        // Setelah itu, 1 backup per minggu selama N minggu.
        'keep_weekly_weeks' => (int) env('MANGGDB_BACKUP_KEEP_WEEKLY_WEEKS', 8),
        // Setelah itu, 1 backup per bulan selama N bulan. Yang lebih tua dihapus.
        'keep_monthly_months' => (int) env('MANGGDB_BACKUP_KEEP_MONTHLY_MONTHS', 4),
        // Batas total ukuran per koneksi per disk. 0 = tanpa batas.
        'max_megabytes' => (int) env('MANGGDB_BACKUP_MAX_MB', 5000),
    ],

    'notifications' => [
        // Alamat email penerima, dipisah koma. Kosong = tanpa email. Memakai MAIL_* aplikasi.
        'mail_to' => $list(env('MANGGDB_BACKUP_NOTIFY_MAIL', '')),
        'on_failure' => true,
        'on_success' => (bool) env('MANGGDB_BACKUP_NOTIFY_SUCCESS', false),
    ],

    // Cara dump: auto (program mysqldump/pg_dump bila ada, kalau tidak ada dump PHP murni
    // untuk MySQL/MariaDB), binary (hanya program), php (hanya dump PHP murni, MySQL/MariaDB).
    'dumper' => env('MANGGDB_BACKUP_DUMPER', 'auto'),

    // Path program database bila tidak ditemukan otomatis.
    'binaries' => [
        'mysqldump' => env('MANGGDB_BACKUP_MYSQLDUMP_PATH'),
        'mysql' => env('MANGGDB_BACKUP_MYSQL_PATH'),
        'pg_dump' => env('MANGGDB_BACKUP_PG_DUMP_PATH'),
        'psql' => env('MANGGDB_BACKUP_PSQL_PATH'),
    ],

    // Koneksi database kosong khusus untuk `manggdb-backup:verify` (uji restore). Isinya
    // DIHAPUS setiap kali verify berjalan, jadi jangan pernah isi dengan database asli.
    // Aplikasi dengan MySQL dan PostgreSQL sekaligus: isi keduanya, pisah koma.
    'verify' => [
        'connection' => env('MANGGDB_BACKUP_VERIFY_CONNECTION'),
    ],

    // URL pemicu untuk hosting tanpa cron: {APP_URL}/{path}/{token}. Aktif bila token diisi
    // (minimal 32 karakter). Panggil tiap 1-5 menit dari layanan cron luar (mis. cron-job.org).
    'trigger' => [
        'token' => env('MANGGDB_BACKUP_TRIGGER_TOKEN'),
        'path' => env('MANGGDB_BACKUP_TRIGGER_PATH', 'manggdb-backup-trigger'),
    ],

    'panel' => [
        // false = panel mati total untuk aplikasi ini, apa pun pengaturan di database.
        'enabled' => (bool) env('MANGGDB_BACKUP_PANEL', true),
        'path' => env('MANGGDB_BACKUP_PANEL_PATH', 'manggdb-backup'),
        'domain' => env('MANGGDB_BACKUP_PANEL_DOMAIN'),
        'middleware' => ['web'],
        // Keluar otomatis setelah tidak ada aktivitas selama N menit.
        'idle_minutes' => (int) env('MANGGDB_BACKUP_PANEL_IDLE_MINUTES', 30),
    ],

    // Batas waktu satu proses dump (detik).
    'timeout' => (int) env('MANGGDB_BACKUP_TIMEOUT', 3600),

    'temporary_directory' => storage_path('app/manggdb-backup-temp'),

];
