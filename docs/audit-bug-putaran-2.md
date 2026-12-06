# Audit bug putaran 2, manggdb-backup v0.3.1 (belum dirilis)

Tanggal: 2026-12-05. Isi: semua yang "belum diuji" di putaran 1, kecuali Google Drive sungguhan (butuh login akun
Google pemilik). Status: **diperbaiki 2026-12-05** (K-BK3 a, K-PN4 a), lihat bagian Perbaikan.

Hasil: 3 bug baru (2 Tinggi, 1 Rendah), 2 keputusan. Tidak ada bug baru di S3, panel lewat HTTP, atau cron/web beda user.

Test pembukti sekarang di grup `audit` (`Putaran2AuditTest`, `PanelPathKosongTest`). BK4 hanya berjalan di MariaDB (lihat cara di `docs/TEMPLATE_TESTING.md`).

## Lingkungan

- Mac: PHP 8.4 + Laravel 13, MySQL 9, PostgreSQL 17.
- Container Linux: PHP 8.4, MariaDB 11.8 (`mariadb-dump`/`mariadb`), RustFS sebagai server S3. Image MinIO resmi
  sudah tidak tersedia untuk publik; RustFS memakai protokol S3 yang sama, dengan pemeriksaan tanda tangan.
- Aplikasi Laravel 13 sungguhan (bukan Testbench) dengan `league/flysystem-aws-s3-v3`, dilayani `php artisan serve`.

## Bug

| ID | Tingkat | Apa yang salah | Dampak | Bukti |
|---|---|---|---|---|
| BK3 | Tinggi | EVENT MySQL/MariaDB tidak ikut di backup. `mysqldump` tidak diberi `--events`, dan dump PHP tidak membaca EVENT sama sekali. | Setelah restore, tugas terjadwal di database (mis. hapus data kedaluwarsa tiap malam) hilang tanpa pesan apa pun. | `test_bk3_...` (MySQL 9 dan MariaDB, kedua dumper) |
| BK4 | Tinggi | Dump PHP melewatkan SEQUENCE MariaDB (`SHOW FULL TABLES` memberi tipe `SEQUENCE`, yang tidak ditangani). `mariadb-dump` sudah benar. | Hosting tanpa `proc_open`/`mariadb-dump` memakai dump PHP. Setelah restore, sequence hilang dan `nextval()` gagal. Tabel yang memakai `DEFAULT NEXTVAL(...)` ikut bermasalah. | `test_bk4_...@php` (MariaDB) |
| PN4 | Rendah | `MANGGDB_BACKUP_PANEL_PATH` kosong membuat panel terpasang di `/`. Route aplikasi menang, jadi panel tidak bisa dibuka di alamat mana pun. Di aplikasi tanpa route `/` atau `/login`, panel justru mengambil alamat itu. | Panel hilang karena salah isi `.env`, tanpa pesan. | `test_pn4_...` |

## Keputusan untuk user

**K-BK3. EVENT di backup.**
- (a) Ikutkan EVENT. `mysqldump --events`, dump PHP membaca `SHOW EVENTS`, wipe MySQL ikut menghapus EVENT. Bila
  user database tidak punya hak EVENT (sebagian hosting), backup tetap jalan tanpa EVENT dengan catatan di riwayat.
- (b) Tidak diikutkan, cukup ditulis di tutorial.
- **Rekomendasi: (a).** Restore seharusnya mengembalikan database seutuhnya.
- Catatan: EVENT yang aktif ikut aktif di database hasil restore `--to` dan di database uji verify (selama verify
  berjalan). Itu sama dengan perilaku `mysqldump --events` biasa.

**K-PN4. Path panel kosong.**
- (a) Dianggap nilai bawaan `manggdb-backup`, dan `check` memberi PERHATIAN.
- (b) Panel dimatikan dengan pesan di `check`.
- **Rekomendasi: (a).**

BK4 tidak perlu keputusan: dump PHP harus menulis `CREATE SEQUENCE` beserta nilai terakhirnya
(`SHOW CREATE SEQUENCE` + `SETVAL`), sama seperti `mariadb-dump`.

## Terbukti benar (lulus)

**S3 (RustFS, protokol S3)**
- `check`: tujuan `s3` bisa ditulis.
- Backup ke `local` + `s3`: ukuran dan SHA-256 di S3 sama dengan log.
- `list --disk=s3`, `restore --disk=s3 --to=...`: 5.000 baris kembali, total harga 12.502.500.000 sama dengan hitungan manual.
- `verify --disk=s3` lulus.
- Aturan simpan di S3: 40 backup harian palsu + 1 asli. Hitungan manual 27 disimpan, 14 dihapus; hasilnya sama.
  File lain di folder tidak disentuh.
- Kredensial salah: status "Sebagian" dengan alasan `SignatureDoesNotMatch`. "Uji tujuan simpan" juga menyebut
  alasan itu (masih terlihat dalam batas 300 karakter). Tick sebelum jeda tidak membuat dump baru. Setelah
  kredensial diperbaiki dan jeda lewat, file yang sama disusulkan ke S3 (checksum sama), tetap 1 dump.

**Panel lewat HTTP sungguhan**
- Login, halaman Ringkasan.
- Unduh dari S3 dengan PIN benar: 200, checksum file unduhan sama dengan log, tercatat di riwayat unduhan.
- PIN salah ditolak.
- URL pemicu: token benar berjalan (`status: done`), token salah 404.

**Cron `root`, web server `www-data`**
- File kunci milik root: `manggdb-backup:run` sebagai www-data memberi pesan izin yang jelas.
- URL pemicu yang dilayani www-data memberi `status: error` dengan pesan yang sama, dan pesannya tercatat di `laravel.log`.
- Cron dan web dengan user yang sama (saran tutorial): backup dan URL pemicu berjalan normal.

**MariaDB 11.8:** suite lengkap 126 test lulus (27 dilewati: PostgreSQL dan uji izin yang tidak berlaku untuk root).
`mariadb-dump` menyimpan dan mengembalikan SEQUENCE dengan benar.

## Perbaikan (2026-12-05)

| ID | Perbaikan |
|---|---|
| BK3 | `mysqldump`/`mariadb-dump` diberi `--events`; dump PHP menulis EVENT (dengan zona waktu EVENT-nya). Bila user database tidak punya hak EVENT, backup tetap berhasil dan riwayat mencatat "EVENT tidak ikut dibackup". `check` juga memberi PERHATIAN. Wipe MySQL ikut menghapus EVENT dan SEQUENCE. |
| BK4 | Dump PHP menulis `CREATE SEQUENCE` + `SETVAL` sebelum tabel (kolom bisa memakai `DEFAULT NEXTVAL`). |
| PN4 | Path panel kosong dianggap `manggdb-backup`; `check` memberi PERHATIAN. |

Regresi: Mac (MySQL 9, PostgreSQL 17) 139 lulus di PHP 8.4 dan 8.5; MariaDB 11.8 139 lulus (28 dilewati), termasuk BK3
kedua dumper, BK4, VF2, dan user tanpa hak EVENT.

## Belum diuji

- **Google Drive sungguhan.** Butuh pemilik akun Google menjalankan `manggdb-backup:gdrive-auth` dan login di browser.
  Yang perlu diuji: upload, unduh, aturan simpan, token dicabut, file besar (di atas 8 MB = upload bertahap).
- AWS S3 asli dan Cloudflare R2. RustFS memakai protokol yang sama, tetapi penyedia bisa berbeda dalam detail.
- Database besar: diuji di putaran 3 (`docs/audit-bug-putaran-3.md`).
