# Rencana uji putaran 1, semua grup

Tanggal: 2026-12-05. Versi: v0.3.0 (commit `a26ad89`). Template: `docs/TEMPLATE_TESTING.md`.

## Baseline

`vendor/bin/phpunit` pada PHP 8.4 + Laravel 13, MySQL 9 dan PostgreSQL 17 lokal: 90 test lulus.

## Dugaan dari membaca kode

| ID | Grup | Dugaan | Tempat | Hasil |
|---|---|---|---|---|
| D28 | Backup | `url` / `DB_URL` diabaikan, dump memakai host bawaan | `src/Support/DatabaseConfig.php:38` | Terbukti, BK1 |
| D57 | Backup | File setengah jadi tertinggal setelah ukuran tidak sama | `src/BackupManager.php:137` | Terbukti, BK2 |
| D1 | Jadwal | Satu tujuan gagal memicu backup penuh tiap jam, tanpa aturan simpan | `src/BackupScheduler.php:82`, `src/BackupManager.php:106` | Terbukti, JD3 |
| D4 | Jadwal | Jadwal berikutnya mengabaikan jeda coba ulang | `src/BackupScheduler.php:99` | Terbukti, JD1 |
| D9 | Jadwal | Kunci tidak bisa dibuka terlihat seperti "sedang berjalan" | `src/Support/Lock.php:26` | Terbukti, JD2 |
| D52 | Restore | Wipe PostgreSQL tidak menghapus function | `src/Restore/DatabaseWiper.php:29` | Terbukti, RS1 + VF1 |
| D54 | Restore | Wipe di luar transaksi psql, pesan "database tidak diubah" salah | `src/Restore/Restorer.php:138` | Terbukti, RS2 |
| D47 | Restore | `mysqldump` menyimpan DEFINER | `src/Dumpers/MysqlDumper.php` | Terbukti, RS4 |
| D51 | Restore | File tidak dicek (gzip/checksum) sebelum wipe | `src/Commands/RestoreCommand.php:96` | Terbukti, RS5 |
| - | Restore | Mengembalikan tabel package gagal bila kolomnya beda | `src/Restore/PackageTables.php:57` | Terbukti, RS3 |
| - | Restore | Extension PostgreSQL gagal bila bukan superuser | | Tidak terbukti (pg_trgm lolos) |
| - | Panel | Tujuan S3 yang dikosongkan tetap lolos validasi | `src/Http/Controllers/SettingsController.php:193` | Terbukti, PN1 |
| - | Panel | Rahasia S3 tidak bisa dihapus | `src/Http/Controllers/SettingsController.php:172` | Terbukti, PN2 |
| - | Panel | Backup yang tersimpan sebagian tidak bisa diunduh | `src/Http/Controllers/DownloadController.php:50` | Terbukti, PN3 |
| - | Tujuan simpan | `throw => false` menyembunyikan alasan gagal | `src/Support/Settings.php:146,158` | Terbukti, TS1 |
| - | Perintah | `panel password` sebelum `install` membuat PIN tidak pernah dibuat | `src/Commands/InstallCommand.php:43` | Terbukti, PI1 |
| D44 | Backup | Sequence MariaDB tidak ikut di dump PHP | `src/Dumpers/PhpMysqlDumper.php` | Belum diuji (perlu MariaDB) |
| D45 | Backup | EVENT MySQL tidak ikut di dump | | Belum diuji |
| D48 | Restore | Memori melonjak saat inflate data yang sangat mudah dimampatkan | | Belum diuji |
| D15 | Panel | Path panel kosong bentrok dengan `/login` aplikasi | | Belum diuji |
| D6 | Jadwal | Susulan hanya di hari yang sama | | Sesuai rancangan, sudah ada di tutorial |

## Hitungan manual

Aturan simpan bawaan (7/16/8/4), 400 backup harian pukul 02:00, dibersihkan 2026-12-04 03:00. Dihitung dengan
skrip Python terpisah dari kode package: 7 + 16 + 9 mingguan + 5 bulanan = 37 disimpan, 363 dihapus. Batas
bulanan 2026-05-16.

## Test yang ditulis

`tests/Feature/Audit/`: `BackupAuditTest`, `JadwalAuditTest`, `AturanSimpanAuditTest`, `RestoreAuditTest`,
`PanelAuditTest`, `TujuanSimpanAuditTest`, `PerintahAuditTest`. Bug terbuka = grup `temuan`, sudah dikeluarkan dari
suite bawaan di `phpunit.xml.dist`.
