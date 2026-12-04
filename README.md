# manggdb-backup

Backup database MySQL, MariaDB, dan PostgreSQL untuk Laravel 11 sampai 13.

- Dump dikompres gzip dan bisa dikunci password (zip AES-256, bisa dibuka 7-Zip).
- Disimpan ke satu atau beberapa tujuan: folder server, S3 (juga MinIO, Cloudflare R2, Wasabi), Google Drive.
- Backup otomatis di jam yang diatur. Kalau server mati saat jamnya, backup jalan begitu server menyala lagi.
- Backup lama dihapus otomatis (harian, mingguan, bulanan, batas ukuran).
- Restore dengan satu perintah, dan uji restore otomatis ke database uji.
- Jalan di shared hosting: dump PHP murni bila `mysqldump` tidak ada, URL pemicu bila tidak ada cron.
- Panel web mandiri dengan password sendiri: status, backup sekarang, unduh berPIN tanpa link yang terlihat, pengaturan.
- Email opsional saat backup gagal.

## Mulai cepat

```bash
composer require manggcen/manggdb-backup
php artisan manggdb-backup:install
```

```env
MANGGDB_BACKUP_CONNECTIONS=mysql
MANGGDB_BACKUP_DISKS=local
MANGGDB_BACKUP_PATH=backups/nama-aplikasi
MANGGDB_BACKUP_PASSWORD=password-backup-yang-panjang
MANGGDB_BACKUP_DAILY_AT=02:00
```

```bash
php artisan manggdb-backup:check
php artisan manggdb-backup:run
```

Pasang cron scheduler Laravel untuk backup otomatis:

```cron
* * * * * cd /path/aplikasi && php artisan schedule:run >> /dev/null 2>&1
```

Panel ada di `https://domain-kamu.com/manggdb-backup`.

**Panduan lengkap: [docs/TUTORIAL.md](docs/TUTORIAL.md)**, mencakup S3, Google Drive, hosting tanpa cron, panel, restore, verify, shared hosting, dan pemecahan masalah.

## Syarat minimal

| Kebutuhan | Keterangan |
|---|---|
| PHP 8.2+ | Ekstensi `pdo`, `zlib`. Ekstensi `zip` dengan AES bila backup diberi password. |
| Laravel 11, 12, atau 13 | Laravel 11 sudah tidak mendapat perbaikan keamanan dan Composer terbaru menolak memasangnya karena ada advisory yang tidak ditambal. Disarankan Laravel 12 atau 13. |
| `proc_open` aktif | Untuk `mysqldump`/`pg_dump`/`mysql`/`psql`. Tanpa ini MySQL tetap bisa dibackup dengan PHP murni; PostgreSQL tidak. |
| `mysqldump` / `mariadb-dump` | Disarankan untuk MySQL/MariaDB. Bila tidak ada, dipakai dump PHP murni. |
| `pg_dump` | Wajib untuk PostgreSQL. **Versinya harus sama atau lebih baru dari server.** |
| `mysql` / `psql` | Untuk restore dan verify. |
| Cron atau URL pemicu | Untuk backup otomatis. |
| Ruang disk sementara | Kira-kira sebesar hasil backup terkompres. |

## Perintah

| Perintah | Fungsi |
|---|---|
| `manggdb-backup:install` | Pasang tabel, buat password panel dan PIN unduh |
| `manggdb-backup:check` | Periksa kesiapan server |
| `manggdb-backup:run` | Backup sekarang |
| `manggdb-backup:list` | Daftar file backup |
| `manggdb-backup:restore` | Restore dari backup |
| `manggdb-backup:verify` | Uji restore ke database uji |
| `manggdb-backup:clean` | Hapus backup lama sesuai aturan simpan |
| `manggdb-backup:panel` | Nyalakan/matikan panel, ganti password/PIN |
| `manggdb-backup:gdrive-auth` | Hubungkan Google Drive |

## Format file

```
{MANGGDB_BACKUP_PATH}/{koneksi}/2026-12-04_02-00-00_{database}.sql.gz        tanpa password
{MANGGDB_BACKUP_PATH}/{koneksi}/2026-12-04_02-00-00_{database}.sql.gz.zip    dengan password
```

Isinya SQL biasa, jadi bisa di-restore tanpa package ini: `gunzip -c file.sql.gz | mysql ...` atau `| psql ...`.

## Pengujian

```bash
composer install
vendor/bin/phpunit
```

Test database memakai MySQL dan PostgreSQL lokal, diatur lewat `MANGGDB_TEST_MYSQL_*` dan `MANGGDB_TEST_PG_*` (lihat `tests/TestCase.php`). Butuh database `manggdb_test` dan `manggdb_verify` di keduanya. Test yang servernya tidak tersedia dilewati.

## Lisensi

MIT
