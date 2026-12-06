# Audit bug putaran 1, manggdb-backup v0.3.0

Tanggal: 2026-12-05. Rencana: `docs/rencana-uji-putaran-1.md`. Status: **semua diperbaiki 2026-12-05** (lihat bagian Perbaikan di akhir).

Hasil: 16 bug terbukti (3 Kritis, 5 Tinggi, 5 Sedang, 3 Rendah). Bukti JD3 ada di grup `audit`, sisanya di grup `temuan`.
Ada 4 bug yang bisa membuat database kosong atau setengah jadi saat restore (RS1, RS2, RS4, RS5). Ada 5 keputusan untuk user.

Test bukti sudah dipindah dari grup `temuan` ke grup `audit` dan sekarang lulus.

## Bug

| ID | Tingkat | Apa yang salah | Dampak | Bukti |
|---|---|---|---|---|
| RS1 | **Kritis** | Wipe PostgreSQL menghapus tabel, view, type, dan sequence, tetapi tidak menghapus function/procedure. Backup yang berisi function gagal di-restore (`function ... already exists`). | `restore --wipe` meninggalkan database **kosong**, tanpa tabel. Aplikasi mati sampai restore diulang ke database lain. | `test_rs1_...` |
| RS2 | **Kritis** | Wipe berjalan sebelum dan di luar transaksi `psql --single-transaction`. Bila restore gagal, pesannya "psql gagal, **database tidak diubah**", padahal semua tabel sudah dihapus. | Pengguna percaya data aman, padahal database kosong. Tutorial juga menulis "kembali seperti sebelum restore". | `test_rs2_...` |
| RS5 | **Kritis** | Restore tidak mengecek file (gzip utuh, checksum) sebelum wipe. Kerusakan baru ketahuan di tengah restore. Pengecek gzip sudah ada (`Archiver.php:42`), tetapi tidak dipakai sebelum restore. | File rusak/terpotong mengosongkan database (PostgreSQL dan MySQL). Bersama BK2, file terpotong bisa jadi "backup terbaru". | `test_rs5_...` |
| BK1 | Tinggi | `DatabaseConfig::fromConnection` mengabaikan `url` (`DB_URL`). Dump memakai `host`/`database`/`username` bawaan (`127.0.0.1`, `laravel`, `root`). | Aplikasi yang memakai `DB_URL` (Laravel Cloud, Railway, Heroku, Forge) selalu gagal backup. Di server yang punya database `laravel` lokal, bisa membackup **database yang salah** tanpa error. | `test_bk1_...` |
| BK2 | Tinggi | Bila ukuran file di tujuan tidak sama setelah upload, file setengah jadi dibiarkan di tujuan itu. | `list`, `restore --disk=...`, `verify`, dan aturan simpan menganggapnya backup terbaru. Restore dari file itu memicu RS5. | `test_bk2_...` |
| JD3 | Tinggi | Satu tujuan gagal terus (mis. kredensial S3 kedaluwarsa): status `failed`, jadwal mencoba ulang dengan **dump baru** tiap 60 menit, dan aturan simpan hanya berjalan setelah backup sukses penuh. | Sekitar 22 backup penuh per hari menumpuk di tujuan yang sehat, tanpa pernah dibersihkan, termasuk batas `max_megabytes`. Disk server bisa penuh dan aplikasi ikut mati. Lihat K-JD1. | `test_satu_tujuan_gagal_terus_...` (grup `audit`) |
| RS4 | Tinggi | `mysqldump` menyimpan `DEFINER=root@...` pada view/trigger/procedure. Dump PHP sudah membuangnya, `mysqldump` belum. | Restore oleh user database biasa (hosting, `--to` ke server lain) gagal dengan error 1227 di tengah file. MySQL tidak atomik, jadi database tertinggal setengah jadi. | `test_rs4_...` |
| VF1 | Tinggi | Akibat RS1: verify kedua dan seterusnya gagal karena function dari verify sebelumnya masih ada di database uji. | Verify mingguan melaporkan GAGAL untuk backup yang sebenarnya sehat. Pengguna berhenti percaya pada verify. | `test_vf1_...` |
| RS3 | Sedang | Mengembalikan tabel package (riwayat, pengaturan, unduhan) menyalin semua kolom. Bila backup dibuat versi package lain dengan kolom berbeda, insert gagal setelah restore selesai. | Muncul saat versi baru menambah kolom. Restore yang sebenarnya berhasil dilaporkan gagal, dan riwayat yang disimpan hilang. | `test_rs3_...` |
| JD2 | Sedang | Kunci (`storage/framework/manggdb-backup.lock`) yang tidak bisa dibuka (cron dan web beda user) dilaporkan "Backup lain sedang berjalan". | Pengguna menunggu backup yang tidak pernah ada. Tombol "Backup sekarang" di panel tidak pernah jalan bila hanya web yang memprosesnya. | `test_jd2_...` |
| PN1 | Sedang | Kolom S3 dikosongkan, tetapi tujuan S3 masih dicentang: validasi lolos karena disk S3 lama masih ada di config request itu. | Pengaturan rusak tersimpan, semua backup berikutnya gagal "disk tidak dikonfigurasi". | `test_pn1_...` |
| PN3 | Sedang | Unduh hanya untuk backup berstatus `success`. Backup yang tersimpan di lokal tetapi gagal di S3 tidak bisa diunduh dari lokal. | Saat S3 bermasalah, panel tidak memberi file apa pun, padahal file utuh ada. Jalan keluar: `restore` lewat CLI. Lihat K-PN1. | `test_pn3_...` |
| TS1 | Sedang | Disk S3/Drive dari panel memakai `throw => false`, jadi alasan gagal hilang. Riwayat hanya menulis "penulisan ditolak". "Uji tujuan simpan" juga hanya menulis "tidak bisa menulis/membaca file uji". | Pengguna tidak tahu bahwa token Drive dicabut atau kredensial S3 salah. | `test_ts1_...` |
| JD1 | Rendah | Setelah backup terjadwal gagal, "Backup otomatis berikutnya" menunjukkan besok 02:00, padahal coba ulang terjadi 60 menit lagi. | Tampilan salah. | `test_jd1_...` |
| PN2 | Rendah | Mengosongkan semua kolom S3 tidak menghapus secret lama (kolom rahasia kosong = pakai yang lama). | Secret S3 tetap tersimpan terenkripsi walau S3 sudah tidak dipakai. | `test_pn2_...` |
| PI1 | Rendah | `panel password` boleh dijalankan sebelum `install`. Setelah itu `install` menganggap panel terpasang, tidak membuat PIN, dan tidak menyalakan panel. | Unduhan tidak pernah bisa sampai `panel pin` dan `panel on` dijalankan. | `test_pi1_...` |

## Keputusan untuk user

**K-RS1. Cara membuat restore PostgreSQL aman (RS1, RS2, VF1).**
- (a) Wipe dan restore dalam satu transaksi psql: `DROP SCHEMA public CASCADE; CREATE SCHEMA public;` lalu isi
  backup, semua di `--single-transaction`. Gagal di mana pun berarti database kembali utuh dan pesannya jujur.
  Butuh user yang memiliki schema `public` (pemilik database; di PostgreSQL 15 ke atas schema itu milik pemilik database).
- (b) Tetap wipe per objek, tambahkan function/procedure/schema lain, dan ubah pesan error.
  Lebih kecil, tetapi restore yang gagal tetap meninggalkan database kosong.
- **Rekomendasi: (a).** Hanya cara ini yang membuat "database tidak diubah" benar.

**K-RS2. DEFINER pada `mysqldump` (RS4).**
- (a) Buang DEFINER dari aliran `mysqldump` saat backup, sama seperti dump PHP.
- (b) Buang saat restore saja. File lama ikut tertolong, tetapi file yang diunduh manual masih membawa DEFINER.
- **Rekomendasi: (a) + (b).** Keduanya hanya penyaringan teks per baris.

**K-JD1. Satu tujuan simpan gagal (JD3).**
- (a) Coba ulang hanya ke tujuan yang gagal dengan file yang sudah ada, tanpa dump baru. Aturan simpan tetap
  berjalan di tujuan yang berhasil. Status baru "sebagian" dengan email.
- (b) Tetap dump baru tiap coba ulang, tetapi aturan simpan berjalan di tujuan yang berhasil.
- (c) Tujuan yang berhasil dianggap cukup: tidak ada coba ulang, hanya email peringatan.
- **Rekomendasi: (a).**

**K-PN1. Unduh backup yang tersimpan sebagian (PN3).**
- (a) Boleh, dari tujuan yang berhasil saja, dengan label "sebagian" di riwayat.
- (b) Tidak boleh (seperti sekarang).
- **Rekomendasi: (a).**

**K-BK1. File setengah jadi (BK2).**
- (a) Hapus file di tujuan yang gagal.
- (b) Upload ke nama sementara (`.part`), lalu ganti nama setelah ukuran cocok. Google Drive dan S3 tidak
  punya rename atomik, jadi butuh salin + hapus.
- **Rekomendasi: (a)**, ditambah pengecekan file sebelum wipe (RS5) sebagai pengaman kedua.

## Terbukti benar (lulus)

- Password database dengan `" ' \ # ; $ @ : / %` dan spasi: backup MySQL (`mysqldump` dan dump PHP), backup
  PostgreSQL, dan restore. Password tidak muncul di pesan.
- Data khusus kembali persis. MySQL (kedua dumper): VARBINARY dengan `\0`, LONGBLOB, emoji, JSON, DECIMAL(20,6),
  DOUBLE, teks berisi SQL. PostgreSQL: bytea, jsonb, text[], timestamptz, numeric(30,10).
- Ukuran dan SHA-256 file di dua tujuan sama dengan log. Tidak ada file sementara tersisa.
- Backup ke Google Drive (tiruan) sama persis dengan file lokal.
- Restore PostgreSQL dengan extension `pg_trgm` oleh pemilik database yang bukan superuser.
- Tick saat kunci dipegang tidak membuat backup. Zona waktu Asia/Jakarta: satu backup per jam backup.
- Aturan simpan 400 hari sesuai hitungan manual. File lain dan folder koneksi lain tidak disentuh.
- Panel: pesan error dan nama file tampil sebagai teks (XSS). Rahasia S3, Drive, dan password backup tidak
  dikirim ke browser.

## Belum diuji / sisa uji manual

- **MariaDB.** Klien MySQL 9 di Mac tidak bisa login ke MariaDB, jadi test audit belum dijalankan di MariaDB.
  Perlu container Linux seperti sebelumnya, atau job MariaDB di CI setelah push.
- Sequence MariaDB di dump PHP (D44), EVENT MySQL (D45), memori saat inflate (D48), path panel kosong (D15).
- S3 sungguhan (SDK S3 tidak terpasang di dev; diuji hanya lewat pengaturan).
- Google Drive sungguhan: token dicabut, kuota penuh, file di atas 1 GB.
- Cron dan web server beda user di server sungguhan (JD2).

## Perbaikan (2026-12-05)

User memilih "perbaiki semuanya" sesuai rekomendasi: K-RS1 (a), K-RS2 (a)+(b), K-JD1 (a), K-PN1 (a), K-BK1 (a).

| ID | Perbaikan | Tempat utama |
|---|---|---|
| RS1, RS2, VF1 | Wipe PostgreSQL berupa satu blok SQL (tabel, view, sequence, function/procedure, type/domain di `public`, schema lain milik user; objek extension tidak disentuh) yang dikirim ke `psql --single-transaction` sebelum isi backup. | `src/Restore/DatabaseWiper.php`, `src/Restore/Restorer.php`, `src/Commands/RestoreCommand.php`, `src/Commands/VerifyCommand.php` |
| RS5 | `BackupFile::verify()` membaca seluruh file dan mencocokkan checksum dari riwayat sebelum probe dan wipe. Baca per 64 KB (D48). | `src/Restore/BackupFile.php` |
| RS4 | `DefinerFilter` per baris (baris INSERT dilewati) di dump `mysqldump` dan di restore MySQL. | `src/Support/DefinerFilter.php`, `src/Dumpers/MysqlDumper.php` |
| RS3 | Hanya kolom yang ada di tabel sekarang yang dikembalikan. | `src/Restore/PackageTables.php` |
| BK1 | `url` diurai dengan `ConfigurationUrlParser` Laravel. | `src/Support/DatabaseConfig.php` |
| BK2, TS1 | Upload lewat disk "strict" (`throw => true`), file gagal / ukuran beda dihapus. Uji tujuan simpan dan unduhan restore juga strict. | `src/Support/Disks.php`, `src/BackupManager.php` |
| JD3, PN3 | Status `partial`; `BackupScheduler` menyusulkan file yang sama ke tujuan yang gagal; aturan simpan berjalan; unduh dan riwayat panel mendukung "Sebagian"; migrasi riwayat lama. | `src/BackupManager.php`, `src/BackupScheduler.php`, `src/Models/BackupLog.php`, `database/migrations/2026_12_06_000000_mark_partial_manggdb_backups.php` |
| JD2 | `Lock::error()` membedakan izin ditolak dari sedang berjalan; `tick` gagal dengan pesan, URL pemicu memberi `status: error`, panel memperingatkan antrian > 3 menit. | `src/Support/Lock.php`, `src/Commands/*`, `src/Http/Controllers/DashboardController.php` |
| JD1 | `nextRun` memasukkan waktu coba ulang. | `src/BackupScheduler.php` |
| PN1, PN2 | Ketersediaan disk S3/Drive dinilai dari isian yang akan disimpan; semua kolom kosong = kredensial dihapus. | `src/Http/Controllers/SettingsController.php` |
| PI1 | `install` melengkapi PIN dan menyalakan panel bila password sudah ada. | `src/Commands/InstallCommand.php` |
| D20 | `GzipWriter` menutup handle saat dump gagal. | `src/Support/GzipWriter.php` |

Test regresi tambahan: `tests/Feature/Audit/PerbaikanPutaran1Test.php` (wipe PostgreSQL lengkap berulang dengan schema lain, enum, domain, function, extension; checksum beda ditolak sebelum wipe MySQL; restore backup lama ber-DEFINER oleh user biasa; tick dengan kunci terkunci; migrasi status; panel "Sebagian"), `tests/Unit/DefinerFilterTest.php`, dan `test_jd3_...` (sehari satu dump, lalu disusulkan setelah tujuan pulih).

Hasil regresi (suite lengkap, karena perubahan menyentuh banyak modul):

| Lingkungan | Hasil |
|---|---|
| PHP 8.4 + Laravel 13, MySQL 9 + PostgreSQL 17 (Mac) | 126 lulus |
| PHP 8.5 + Laravel 13 | 126 lulus |
| PHP 8.3 + Laravel 13 | 126 lulus |
| PHP 8.2 + Laravel 12 | 126 lulus |
| PHP 8.4 + Laravel 11 | 126 lulus |
| PHP 8.2 Linux + MariaDB 11.8 (`mariadb-dump`/`mariadb`) | 99 lulus, 27 dilewati (25 butuh PostgreSQL, 2 uji izin file tidak berlaku untuk root) |

Masih belum diuji: sequence MariaDB di dump PHP (D44), EVENT MySQL (D45), path panel kosong (D15), S3 dan Google Drive sungguhan, cron dan web server beda user di server sungguhan.
