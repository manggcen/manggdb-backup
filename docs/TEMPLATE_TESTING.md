# Template Testing manggdb-backup

Dibuat 2026-12-05 dengan skill dit-tolongin-dit, disesuaikan dari template testing aplikasi lain milik pengembang.
Dokumen ini berisi aturan khusus package; alur umum (langkah 0 sampai 14) ada di skill.

## 1. Aturan khusus package

- Bahasa: Indonesia. Istilah mengikuti panel dan perintah (`Ringkasan`, `Pengaturan`, `Keamanan`, `Tujuan simpan`,
  `Aturan simpan`, `manggdb-backup:restore`, dan seterusnya).
- Database produksi pengguna bisa MySQL, MariaDB, atau PostgreSQL, jadi **semua test database dijalankan di ketiganya**.
  MariaDB lewat container (lihat bagian 2).
- Database test: `manggdb_test` dan `manggdb_verify` (MySQL, MariaDB, PostgreSQL). **Bukan** database aplikasi mana pun.
  Test me-wipe kedua database ini.
- Kode package tidak diubah selama pengujian. Bug dicatat dulu dengan bukti test, diperbaiki setelah user memutuskan.
- Setiap bug yang diperbaiki punya test regresi yang namanya memuat ID temuan.
- Kegagalan test bawaan lama: belum ada (semua lulus per 2026-12-05). Grup `temuan` dikeluarkan dari suite bawaan di `phpunit.xml.dist` dan saat ini kosong.

## 2. Menjalankan test

    cd ~/www/manggdb-backup
    export MANGGDB_TEST_PG_USERNAME=$USER \
           MANGGDB_TEST_MYSQL_PASSWORD=<password root MySQL lokal>
    vendor/bin/phpunit                          # semua (PHP 8.4, Laravel 13)
    vendor/bin/phpunit --group=temuan           # bug yang masih terbuka
    vendor/bin/phpunit --group=audit-besar      # data besar, lambat

S3: image MinIO resmi sudah tidak publik; pakai `rustfs/rustfs` (env `RUSTFS_ACCESS_KEY`, `RUSTFS_SECRET_KEY`, port 9000).

MariaDB (Linux, hanya `mariadb-dump`/`mariadb`):

    colima start
    docker run -d --name manggdb-mariadb -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=manggdb_test -p 3307:3306 mariadb:11.8
    docker exec manggdb-mariadb mariadb -uroot -proot -e 'CREATE DATABASE manggdb_verify'
    MANGGDB_TEST_MYSQL_PORT=3307 MANGGDB_TEST_MYSQL_PASSWORD=root vendor/bin/phpunit

Versi PHP/Laravel lain: salin repo tanpa `vendor`, `composer update` dengan PHP yang dituju
(`/opt/homebrew/opt/php@8.2/bin/php`, `php@8.3`, `php` = 8.5). CI GitHub menjalankan matriks PHP 8.2 sampai 8.5
× Laravel 11 sampai 13 + MariaDB.

## 3. Invarian yang dicek setelah setiap langkah

**Backup**
- [ ] Setiap backup punya satu baris log. Status `success` hanya bila file tersimpan utuh di **semua** tujuan.
- [ ] File di setiap tujuan: ukuran = `file_size` di log, SHA-256 = `checksum` di log, gzip utuh, zip AES bila berpassword.
- [ ] Tidak ada file sementara tersisa (`temporary_directory`, file opsi MySQL di `/tmp`).
- [ ] Isi dump bisa di-restore dan datanya sama persis (baris, karakter khusus, biner, NULL, BIT, kolom generated).
- [ ] Tabel `exclude_tables` tidak ada; tabel `schema_only_tables` ada tanpa isi.
- [ ] Password database tidak pernah muncul di argumen proses, log, atau pesan error.

**Jadwal**
- [ ] Tepat satu backup terjadwal per jam backup; backup susulan bila server mati di jamnya; coba ulang setelah jeda.
- [ ] Tidak ada dua backup berjalan bersamaan (kunci). Baris `running` yatim ditandai gagal.
- [ ] "Backup otomatis berikutnya" di panel = waktu backup yang benar-benar akan terjadi.

**Aturan simpan**
- [ ] Yang dihapus = hitungan manual; backup terbaru tidak pernah dihapus; file lain di folder tidak disentuh.

**Restore & verify**
- [ ] Database tujuan tidak disentuh bila restore tidak bisa dimulai atau gagal (atau pesan errornya jujur).
- [ ] Verify tidak pernah menyentuh database asli; database uji kosong lagi setelahnya; bisa dijalankan berulang.
- [ ] Riwayat backup, password panel, dan PIN tidak mundur setelah restore database aplikasi sendiri.

**Panel**
- [ ] Semua halaman butuh login; panel mati/belum diinstal = 404 di semua route.
- [ ] Unduh hanya dengan PIN benar, file = file asli, tercatat; batas percobaan login dan PIN.
- [ ] Nilai rahasia terenkripsi di database dan tidak pernah dikirim balik ke browser.
- [ ] Teks dari luar (pesan error, nama file, nama koneksi) tampil sebagai teks (XSS).

## 4. Kasus tepi khusus package

- Password database berisi `"`, `'`, `\`, `#`, `;`, spasi, `$`, `@`, `:`, `/`.
- Koneksi memakai `DB_URL`, `unix_socket`, `read`/`write` terpisah, `sslmode`.
- Klien database tidak cocok dengan server (MySQL 9 ke MariaDB, `pg_dump` lebih lama dari server).
- `proc_open` mati, `mysqldump` tidak ada, ekstensi zip tanpa AES.
- Database punya view, trigger, procedure/function, sequence, extension, kolom generated, BLOB, BIT, JSON, emoji.
- Restore oleh user database yang bukan pemilik/superuser (hosting).
- Satu tujuan simpan gagal, gagal di tengah upload, disk penuh.
- Zona waktu aplikasi bukan UTC; jam backup dekat tengah malam.
- File kunci/tick tidak bisa ditulis (cron dan web server beda user).
- `APP_KEY` berganti (pengaturan rahasia tidak terbaca).

## 5. Konsistensi antar tampilan

| Angka | Harus sama di |
|---|---|
| Backup terakhir (waktu, ukuran, tujuan) | Ringkasan panel, `manggdb-backup:list`, file di disk, log |
| Jadwal berikutnya | Ringkasan panel, perilaku `tick` sebenarnya |
| Ukuran & checksum | log, file di setiap disk, file yang diunduh dari panel |
| Status verify | `manggdb-backup:verify`, riwayat panel |

## 6. Peta grup & status

| # | Grup | Isi | Prefix temuan | Status |
|---|---|---|---|---|
| 1 | Backup | dump MySQL/MariaDB/PostgreSQL/PHP, gzip, zip, simpan ke tujuan, log | BK | Putaran 1 2026-12-05 |
| 2 | Jadwal & pemicu | tick, susulan, coba ulang, kunci, URL pemicu, tombol Backup sekarang | JD | Putaran 1 2026-12-05 |
| 3 | Aturan simpan | retention, clean, list | AS | Putaran 1 2026-12-05 |
| 4 | Restore & verify | restore, wipe, verify, tabel package | RS | Putaran 1 2026-12-05 |
| 5 | Panel | login, unduh PIN, pengaturan, keamanan, on/off | PN | Putaran 1 2026-12-05 |
| 6 | Tujuan simpan | local, S3, Google Drive | TS | Putaran 1 2026-12-05 |
| 7 | Perintah & instalasi | install, check, panel, gdrive-auth | PI | Putaran 1 2026-12-05 |

Log putaran:

| Tanggal | Grup | Putaran | Bug (K/T/S/R) | Bug kehilangan data | Keputusan | Test | Full suite | Commit |
|---|---|---|---|---|---|---|---|---|
| 2026-12-05 | Semua (7 grup) | 1 | 16 (3/5/5/3)* | 4 (RS1, RS2, RS5, RS4) | K-RS1, K-RS2, K-JD1, K-PN1, K-BK1 menunggu | 103 lulus + 15 `temuan` merah | 103 lulus | belum |
| 2026-12-05 | Semua (7 grup) | 1, perbaikan | 16 diperbaiki | - | semua opsi rekomendasi | 126 lulus | 126 lulus di PHP 8.2-8.5, Laravel 11-13; MariaDB 99 lulus + 27 dilewati | belum |
| 2026-12-05 | Sisa putaran 1 (S3, HTTP, beda user, EVENT, SEQUENCE, path panel) | 2 | 3 (0/2/0/1) | - | K-BK3, K-PN4 menunggu | 127 lulus + 3 `temuan` merah (+2 hanya MariaDB) | 127 lulus; MariaDB 126 lulus | belum |
| 2026-12-05 | Putaran 2 diperbaiki + tinjau ulang perubahan, data besar, `check` | 2 perbaikan, 3 | 3 diperbaiki + 8 baru (0/5/1/2), semua diperbaiki | BK6 (isi data diubah saat restore) | K-BK3 a, K-PN4 a | 139 lulus; `audit-besar` 5 lulus | 139 lulus PHP 8.4/8.5; MariaDB 139 lulus + 28 dilewati | belum |
| 2026-12-06 | Uji sungguhan S3, Google Drive, upgrade, PostgreSQL, 1 GB | 4 | 5 (0/0/1/4), semua diperbaiki | - | - | 144 lulus | 144 lulus PHP 8.4/8.5 | v0.3.1 |

\* Kritis/Tinggi/Sedang/Rendah. Detail: `docs/audit-bug-putaran-1.md`.

## 7. Helper test yang sudah ada

| Helper | Isi |
|---|---|
| `tests/TestCase.php` | koneksi `pg_test`, `pg_verify`, `mysql_test`, `mysql_verify`, disk `backups`, `requireConnection()`, `readBackup()` |
| `tests/Feature/DatabaseBackupTestCase.php` | tabel contoh + alur backup/restore/verify, dijalankan untuk MySQL dan PostgreSQL |
| `tests/Support/FakeGoogleDrive.php` | Google Drive tiruan lewat `Http::fake` |
| `tests/Feature/Audit/` | test putaran audit (`temuan` = bug terbuka, `audit-besar` = data besar) |
