# manggdb-backup

Backup database MySQL, MariaDB, dan PostgreSQL untuk Laravel 11 sampai 13.

- Dump dikompres gzip dan bisa dikunci password (zip AES-256, bisa dibuka 7-Zip).
- Disimpan ke satu atau beberapa tujuan: folder server, S3 (juga MinIO, Cloudflare R2, Wasabi, dan penyedia S3 lokal), Google Drive.
- Backup otomatis di jam yang diatur. Kalau server mati saat jamnya, backup jalan begitu server menyala lagi.
- Kalau satu tujuan gagal (koneksi putus, kunci salah, akses Google dicabut), backup tercatat **sebagian** dan file yang sama disusulkan otomatis, tanpa dump ulang.
- Backup lama dihapus otomatis (harian, mingguan, bulanan, batas ukuran). File lain di folder yang sama tidak disentuh.
- Restore dengan satu perintah, dan uji restore otomatis ke database uji (`verify`).
- Jalan di shared hosting: dump PHP murni bila `mysqldump` tidak ada, URL pemicu bila tidak ada cron.
- Panel web mandiri dengan password sendiri: status, kalender backup, backup sekarang, unduh berPIN tanpa link yang terlihat, pengaturan S3/Google Drive.
- Email opsional saat backup gagal atau tersimpan sebagian.

## Apa yang ikut dibackup

- Tabel dan isinya, view, trigger, procedure, function.
- MySQL/MariaDB: EVENT (bila user database punya hak EVENT) dan SEQUENCE MariaDB.
- PostgreSQL: semua yang ditulis `pg_dump`, termasuk sequence, enum, dan extension.
- Data biner besar (BLOB/bytea). Kolom berisi file puluhan sampai ratusan MB tetap bisa dibackup dengan `memory_limit` 128M.
- Bisa mengecualikan tabel, atau hanya menyimpan strukturnya (mis. tabel log).

## Keamanan data

- **Konsisten:** dump diambil dari satu snapshot transaksi, jadi aplikasi tetap jalan dan semua tabel InnoDB/PostgreSQL tersimpan pada titik waktu yang sama. Tabel MyISAM (yang tidak ikut snapshot) disebut di riwayat dan di `check`.
- **Utuh:** setiap file dicek gzip-nya sampai akhir, ukurannya dicocokkan setelah upload, dan checksum SHA-256 dicatat.
- **Restore tidak merusak:** file dan checksum diperiksa sebelum database disentuh. Restore PostgreSQL berjalan dalam satu transaksi: kalau gagal, database kembali seperti semula.
- **Restore di hosting:** `DEFINER=user@host` dibuang, jadi restore tidak butuh hak SUPER.
- **Rahasia tidak bocor:** password database diberikan ke `mysqldump` lewat file sementara (tidak terlihat di `ps`), file backup lokal hanya bisa dibaca pemiliknya (0600), dan pesan error tidak memuat isi data.
- **Google Drive** memakai akses `drive.file`: package hanya bisa melihat file yang dibuatnya sendiri.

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

**Panduan lengkap: [docs/TUTORIAL.md](docs/TUTORIAL.md)**, mencakup S3, Google Drive, hosting tanpa cron, panel, restore, verify, shared hosting, dan pemecahan masalah. Perubahan tiap versi ada di [CHANGELOG.md](CHANGELOG.md).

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

CI menjalankan PHP 8.2 sampai 8.5 dengan Laravel 11 sampai 13, di MySQL, PostgreSQL, dan MariaDB. Uji data besar (300 ribu baris + BLOB 30 MB) terpisah karena lambat:

```bash
vendor/bin/phpunit --group=audit-besar -d memory_limit=512M
```

## Lisensi

MIT
