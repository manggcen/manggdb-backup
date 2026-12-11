# Tutorial manggdb-backup

Panduan lengkap memasang dan memakai `manggcen/manggdb-backup` di aplikasi Laravel, dari instalasi sampai restore.

Daftar isi:

1. [Cara kerja singkat](#1-cara-kerja-singkat)
2. [Syarat](#2-syarat)
3. [Instalasi](#3-instalasi)
4. [Backup otomatis: cron](#4-backup-otomatis-cron)
5. [Hosting tanpa cron: URL pemicu](#5-hosting-tanpa-cron-url-pemicu)
6. [Pengaturan lewat .env](#6-pengaturan-lewat-env)
7. [Tujuan simpan: local, S3, Google Drive](#7-tujuan-simpan)
8. [Panel web](#8-panel-web)
9. [Restore](#9-restore)
10. [Uji restore otomatis (verify)](#10-uji-restore-otomatis-verify)
11. [Email pemberitahuan](#11-email-pemberitahuan)
12. [Shared hosting](#12-shared-hosting)
13. [Pemecahan masalah](#13-pemecahan-masalah)
14. [Daftar perintah](#14-daftar-perintah)

---

## 1. Cara kerja singkat

Setiap backup berjalan seperti ini:

1. Database di-dump dari satu snapshot transaksi, jadi aplikasi tetap jalan dan semua tabel tersimpan pada titik waktu yang sama: `mysqldump`/`mariadb-dump` untuk MySQL/MariaDB, `pg_dump` untuk PostgreSQL. Bila `mysqldump` tidak bisa dipakai, MySQL/MariaDB di-dump dengan PHP murni. Yang ikut: tabel, isi, view, trigger, procedure, function, EVENT, dan SEQUENCE MariaDB.
2. Hasilnya langsung dikompres gzip sambil berjalan, jadi tidak ada file SQL mentah besar di disk.
3. File gzip dicek utuh sampai akhir, dan checksum SHA-256-nya dicatat.
4. Bila password diisi, file dibungkus zip AES-256.
5. File disimpan ke setiap tujuan (local, S3, Google Drive), lalu ukurannya dicocokkan. Bila ada tujuan yang gagal, backup dicatat **sebagian** dan file yang sama disusulkan otomatis setelah `MANGGDB_BACKUP_RETRY_AFTER` menit.
6. Hasilnya dicatat di tabel `manggdb_backup_logs`, backup lama dihapus sesuai aturan simpan, dan email dikirim bila diatur.

Backup otomatis tidak bergantung pada jam yang tepat. Setiap menit package mengecek: "jam backup sudah lewat dan belum ada backup sukses sejak jam itu?" Kalau server mati tepat di jam backup, backup tetap jalan begitu server menyala lagi.

## 2. Syarat

| Kebutuhan | Keterangan |
|---|---|
| PHP 8.2 atau lebih baru | Ekstensi `pdo`, `zlib`. Ekstensi `zip` bila backup diberi password. |
| Laravel 11, 12, atau 13 | Laravel 11 sudah tidak mendapat perbaikan keamanan, dan Composer terbaru menolak memasang paket `illuminate/*` 11.x karena advisory yang tidak ditambal. Disarankan Laravel 12 atau 13. |
| Database | MySQL, MariaDB, atau PostgreSQL. |
| `proc_open` aktif | Untuk menjalankan `mysqldump`/`pg_dump`/`mysql`/`psql`. Tanpa ini, MySQL tetap bisa dibackup dengan PHP murni, PostgreSQL tidak. |
| `mysqldump` atau `mariadb-dump` | Disarankan untuk MySQL/MariaDB (lebih cepat). Paket `mysql-client` atau `mariadb-client`. |
| `pg_dump` dan `psql` | Wajib untuk PostgreSQL. Versi `pg_dump` harus sama atau lebih baru dari server. Paket `postgresql-client-XX`. |
| `mysql` / `psql` | Dibutuhkan untuk restore dan verify. |
| Cron atau URL pemicu | Untuk backup otomatis. |

Pasang program database di Ubuntu/Debian:

```bash
# MySQL
sudo apt install mysql-client
# MariaDB
sudo apt install mariadb-client
# PostgreSQL (ganti 16 dengan versi server)
sudo apt install postgresql-client-16
```

Untuk PostgreSQL versi terbaru yang belum ada di repositori Ubuntu, tambahkan repositori resmi PostgreSQL (apt.postgresql.org) lalu pasang `postgresql-client-XX` yang sesuai.

## 3. Instalasi

```bash
composer require manggcen/manggdb-backup
php artisan manggdb-backup:install
```

Di skrip deploy (tanpa tanya-jawab), isi password dan PIN lewat opsi: `php artisan manggdb-backup:install --no-interaction --password=... --pin=...`.

`manggdb-backup:install` akan:

1. Menjalankan migrate bila tabel package belum ada.
2. Mendeteksi server: database yang dipakai (MySQL, MariaDB, atau PostgreSQL, beserta versinya), cara backup yang bisa dipakai, dan cara menjalankan jadwal. Semuanya dipilih sendiri, tidak perlu diatur.
3. Meminta **password panel** (minimal 10 karakter) dan **PIN unduh** (6 sampai 8 angka).
4. Menyalakan panel dan menampilkan alamatnya.

Hosting yang mematikan `proc_open` butuh langkah Composer yang sedikit berbeda, lihat [Shared hosting](#12-shared-hosting).

Orang yang pertama kali menjalankan perintah ini adalah pemilik panel. Menjalankan `install` lagi tidak mengganti password maupun PIN. Simpan keduanya di tempat aman: keduanya disimpan sebagai hash, jadi tidak bisa dilihat lagi, hanya bisa diganti.

Tidak ingin panel web sama sekali:

```bash
php artisan manggdb-backup:install --no-panel
```

Lalu isi pengaturan dasar di `.env` (lengkapnya di [bagian 6](#6-pengaturan-lewat-env)):

```env
MANGGDB_BACKUP_CONNECTIONS=mysql
MANGGDB_BACKUP_DISKS=local
MANGGDB_BACKUP_PATH=backups/nama-aplikasi
MANGGDB_BACKUP_PASSWORD=password-backup-yang-panjang
MANGGDB_BACKUP_DAILY_AT=02:00
```

Periksa kesiapan server dan coba backup pertama:

```bash
php artisan manggdb-backup:check
php artisan manggdb-backup:run
php artisan manggdb-backup:list
```

`check` menandai setiap bagian dengan OK, GAGAL, atau PERHATIAN. Perbaiki semua yang GAGAL sebelum mengandalkan backup otomatis.

## 4. Backup otomatis: cron

Package mendaftarkan `manggdb-backup:tick` ke scheduler Laravel setiap menit. Yang perlu kamu pasang hanya cron scheduler Laravel (sekali untuk seluruh aplikasi):

```bash
crontab -e
```

```cron
* * * * * cd /var/www/aplikasi && php artisan schedule:run >> /dev/null 2>&1
```

Cek scheduler sudah melihat tugas backup:

```bash
php artisan schedule:list
```

Jam backup diatur dengan `MANGGDB_BACKUP_DAILY_AT` (zona waktu `APP_TIMEZONE` / `config/app.php`). Boleh lebih dari satu jam: `02:00,13:00`.

Perilaku jadwal:

- Backup berjalan begitu jam lewat dan belum ada backup sukses sejak jam itu, termasuk backup manual.
- Server mati di jam backup: backup jalan saat server menyala lagi di hari yang sama.
- Backup terjadwal gagal (misalnya internet putus): dicoba lagi setelah 60 menit (`MANGGDB_BACKUP_RETRY_AFTER`).
- Hanya satu backup berjalan dalam satu waktu (kunci `flock`). Kuncinya lepas sendiri bila proses mati.

Mematikan backup otomatis tanpa mencopot package: `MANGGDB_BACKUP_SCHEDULE=false`.

## 5. Hosting tanpa cron: URL pemicu

Kalau hosting tidak menyediakan cron, pakai layanan cron luar (misalnya cron-job.org, gratis) untuk memanggil URL pemicu.

1. Buat token acak minimal 32 karakter:

   ```bash
   php -r "echo bin2hex(random_bytes(24)), PHP_EOL;"
   ```

2. Isi `.env`:

   ```env
   MANGGDB_BACKUP_TRIGGER_TOKEN=hasil-token-tadi
   ```

3. Di layanan cron luar, buat tugas yang memanggil URL ini setiap 5 menit:

   ```
   https://domain-kamu.com/manggdb-backup-trigger/hasil-token-tadi
   ```

URL ini langsung membalas `202` lalu menjalankan backup setelah respons terkirim, jadi layanan cron tidak kena timeout. Token salah dibalas `404`. Untuk mencoba dan melihat hasilnya langsung, tambahkan `?wait=1` di akhir URL.

Jaga token ini seperti password. Siapa pun yang tahu URL-nya bisa memicu backup (tidak bisa mengunduh apa pun). Ganti token bila bocor. Path URL bisa diganti dengan `MANGGDB_BACKUP_TRIGGER_PATH`.

## 6. Pengaturan lewat .env

Semua pengaturan punya nilai bawaan. Isi yang perlu saja. Pengaturan yang diubah di panel menggantikan nilai `.env`.

| Variabel | Bawaan | Fungsi |
|---|---|---|
| `MANGGDB_BACKUP_CONNECTIONS` | `DB_CONNECTION` | Koneksi di `config/database.php` yang dibackup, pisah koma. |
| `MANGGDB_BACKUP_DISKS` | `local` | Disk di `config/filesystems.php` tujuan simpan, pisah koma. |
| `MANGGDB_BACKUP_PATH` | `manggdb-backups/{nama-app}` | Folder di setiap disk. Isi tetap supaya tidak ikut berubah saat `APP_NAME` diganti. |
| `MANGGDB_BACKUP_PASSWORD` | kosong | Password zip AES-256. Kosong berarti tanpa password. |
| `MANGGDB_BACKUP_DAILY_AT` | `02:00` | Jam backup harian, pisah koma. |
| `MANGGDB_BACKUP_SCHEDULE` | `true` | `false` mematikan backup otomatis. |
| `MANGGDB_BACKUP_RETRY_AFTER` | `60` | Menit sebelum backup terjadwal yang gagal dicoba lagi, atau sebelum tujuan simpan yang gagal disusulkan. |
| `MANGGDB_BACKUP_EXCLUDE_TABLES` | kosong | Tabel yang tidak dibackup sama sekali. |
| `MANGGDB_BACKUP_SCHEMA_ONLY_TABLES` | `sessions,cache,cache_locks` | Tabel yang hanya dibackup strukturnya. |
| `MANGGDB_BACKUP_COMPRESSION_LEVEL` | `6` | Level gzip 1 (cepat) sampai 9 (paling kecil). |
| `MANGGDB_BACKUP_KEEP_ALL_DAYS` | `7` | Semua backup disimpan selama N hari. |
| `MANGGDB_BACKUP_KEEP_DAILY_DAYS` | `16` | Lalu 1 backup per hari selama N hari. |
| `MANGGDB_BACKUP_KEEP_WEEKLY_WEEKS` | `8` | Lalu 1 backup per minggu selama N minggu. |
| `MANGGDB_BACKUP_KEEP_MONTHLY_MONTHS` | `4` | Lalu 1 backup per bulan selama N bulan. |
| `MANGGDB_BACKUP_MAX_MB` | `5000` | Batas total per database per disk. `0` = tanpa batas. |
| `MANGGDB_BACKUP_CLEANUP` | `true` | `false` mematikan penghapusan backup lama otomatis. |
| `MANGGDB_BACKUP_NOTIFY_MAIL` | kosong | Email penerima, pisah koma. |
| `MANGGDB_BACKUP_NOTIFY_SUCCESS` | `false` | Kirim email juga saat berhasil. |
| `MANGGDB_BACKUP_DUMPER` | `auto` | `auto`, `binary` (hanya program), atau `php` (hanya PHP murni, MySQL/MariaDB). |
| `MANGGDB_BACKUP_MYSQLDUMP_PATH` | otomatis | Path `mysqldump` bila tidak ketemu. |
| `MANGGDB_BACKUP_MYSQL_PATH` | otomatis | Path `mysql` untuk restore. |
| `MANGGDB_BACKUP_PG_DUMP_PATH` | otomatis | Path `pg_dump`. |
| `MANGGDB_BACKUP_PSQL_PATH` | otomatis | Path `psql` untuk restore. |
| `MANGGDB_BACKUP_TIMEOUT` | `3600` | Batas waktu satu proses dump/restore (detik). |
| `MANGGDB_BACKUP_VERIFY_CONNECTION` | kosong | Koneksi database kosong untuk uji restore. |
| `MANGGDB_BACKUP_TRIGGER_TOKEN` | kosong | Token URL pemicu (minimal 32 karakter). |
| `MANGGDB_BACKUP_TRIGGER_PATH` | `manggdb-backup-trigger` | Path URL pemicu. |
| `MANGGDB_BACKUP_PANEL` | `true` | `false` menutup panel apa pun pengaturan di database. |
| `MANGGDB_BACKUP_PANEL_PATH` | `manggdb-backup` | Alamat panel. Ganti dengan yang sulit ditebak bila perlu. |
| `MANGGDB_BACKUP_PANEL_DOMAIN` | kosong | Batasi panel ke satu domain/subdomain. |
| `MANGGDB_BACKUP_PANEL_IDLE_MINUTES` | `30` | Keluar otomatis setelah tidak aktif. |

Pengaturan yang lebih jarang diubah ada di file config. Terbitkan bila perlu:

```bash
php artisan vendor:publish --tag=manggdb-backup-config
```

### Lokasi dan nama file

```
{PATH}/{koneksi}/2026-12-04_02-00-00_{database}.sql.gz        tanpa password
{PATH}/{koneksi}/2026-12-04_02-00-00_{database}.sql.gz.zip    dengan password
```

Penghapusan backup lama hanya menyentuh file dengan pola nama ini. File lain di folder yang sama aman.

### Aturan simpan, contoh

Dengan nilai bawaan dan backup setiap hari, kira-kira tersisa: 7 backup harian minggu ini, 16 backup harian sebelumnya, 8 backup mingguan, dan 4 backup bulanan. Backup terbaru tidak pernah dihapus, walau batas ukuran terlampaui.

## 7. Tujuan simpan

Bisa lebih dari satu sekaligus. Kalau satu tujuan gagal, tujuan lain tetap diisi dan backup dicatat **sebagian** (warna kuning di panel, email dikirim seperti saat gagal). File yang sudah tersimpan bisa diunduh dan di-restore. Tujuan yang gagal dicoba lagi otomatis setiap `MANGGDB_BACKUP_RETRY_AFTER` menit dengan **file yang sama**, tanpa dump baru, jadi tujuan yang sehat tidak penuh oleh salinan. File setengah jadi di tujuan yang gagal dihapus.

### Local

Disk `local` bawaan Laravel (`storage/app/private` di Laravel 11 ke atas). Cukup untuk percobaan, tetapi backup di server yang sama hilang bila servernya rusak. Pakai juga tujuan di luar server.

Jangan pernah memakai disk `public`: isinya bisa diakses lewat internet. Panel menolak disk ini.

File backup di disk local ditulis dengan izin 0600, jadi user lain di server yang sama (shared hosting) tidak bisa membacanya.

### S3, MinIO, Cloudflare R2, Wasabi

```bash
composer require league/flysystem-aws-s3-v3 "^3.0"
```

**AWS asli atau penyedia lain?** Penyedia seperti IDCloudHost memakai cara yang sama dengan AWS S3. Yang membedakan hanya isian ini:

| Penyedia | Endpoint | Path-style | Region |
|---|---|---|---|
| AWS asli | kosongkan | tidak | region bucket, mis. `ap-southeast-1` |
| IDCloudHost | `https://is3.cloudhost.id` | ya | sesuai keterangan penyedia, mis. `ap-southeast-1` |
| MinIO | alamat server MinIO | ya | `us-east-1` kecuali diubah di server |
| Cloudflare R2 | `https://ID-AKUN.r2.cloudflarestorage.com` | tidak | `auto` |
| Wasabi | `https://s3.REGION.wasabisys.com` | tidak | sama dengan di endpoint |

**Isi di `.env` atau di panel?** Pilih salah satu. Keduanya adalah tujuan simpan yang berbeda:

| Nama di panel | Nama disk | Kredensialnya dari |
|---|---|---|
| S3 dari file .env | `s3` | `AWS_*` di `.env` |
| S3 dari panel ini | `manggdb-s3` | bagian S3 di Pengaturan panel, disimpan terenkripsi |

Mengisi S3 di panel tetapi mencentang `s3` tidak akan jalan, begitu juga sebaliknya.

**Cara A, lewat `.env`** (disk `s3` bawaan Laravel):

```env
AWS_ACCESS_KEY_ID=...
AWS_SECRET_ACCESS_KEY=...
AWS_DEFAULT_REGION=ap-southeast-1
AWS_BUCKET=nama-bucket
# Selain AWS asli (lihat tabel di atas):
AWS_ENDPOINT=https://...
AWS_USE_PATH_STYLE_ENDPOINT=true

MANGGDB_BACKUP_DISKS=s3,local
```

**Cara B, lewat panel**: isi bagian S3 di Pengaturan, centang **S3 dari panel ini** di Tujuan simpan, simpan, lalu tekan "Uji tujuan simpan".

Saran: buat access key khusus backup yang hanya boleh menulis, membaca, dan menghapus di bucket itu saja.

### Google Drive

Package memakai OAuth dengan akun Google kamu sendiri. Service account tidak bisa dipakai untuk Google Drive pribadi (kuota penyimpanannya nol).

**Langkah 1. Buat OAuth Client di Google Cloud Console**

1. Buat project: https://console.cloud.google.com/projectcreate. Pastikan project itu yang terpilih di kiri atas.
2. Aktifkan Drive API: https://console.cloud.google.com/apis/library/drive.googleapis.com, klik **Enable**.
3. Isi data aplikasi: https://console.cloud.google.com/auth/overview, klik **Get started**. Isi nama aplikasi, email dukungan, Audience **External**, email kontak, lalu **Create**.
4. Atur siapa yang boleh login: https://console.cloud.google.com/auth/audience. Ada dua pilihan:
   - **Publish app** (status **In production**). Token tidak kedaluwarsa. Google bisa meminta data branding (halaman beranda, kebijakan privasi, domain) sebelum bisa diterbitkan. Akses `drive.file` tidak butuh verifikasi Google; saat login muncul peringatan "Google hasn't verified this app", klik **Advanced** lalu lanjutkan.
   - **Tetap Testing**, lalu tambahkan email akun Google tujuan backup di **Test users**. Lebih cepat, tetapi **akses kedaluwarsa setiap 7 hari**: backup ke Drive tercatat "Sebagian" dengan pesan `invalid_grant`, dan `gdrive-auth` harus dijalankan ulang. Cocok untuk mencoba, tidak untuk produksi.

   Akun yang belum ada di Test users akan ditolak dengan "Access blocked ... Error 403: access_denied".
5. Buat client: https://console.cloud.google.com/auth/clients/create, jenis **Desktop app**, lalu **Create**. Catat **Client ID** dan **Client secret** (atau **Download JSON**). Secret hanya tampil sekali; bila terlewat, buka client itu dan klik **Add secret**.

**Langkah 2. Hubungkan dari server**

```bash
php artisan manggdb-backup:gdrive-auth
```

1. Masukkan Client ID dan Client secret.
2. Buka link yang ditampilkan di browser mana pun (boleh di laptop), login dengan akun Google tujuan backup, lalu izinkan.
3. Browser pindah ke alamat `http://127.0.0.1:8765/?code=...` dan halamannya gagal dibuka. Itu normal. Salin seluruh alamat dari address bar dan tempel ke terminal.
4. Jawab "ya" untuk menyimpan ke pengaturan. Disk `manggdb-gdrive` siap.
5. Tambahkan `manggdb-gdrive` ke tujuan simpan, lewat panel atau `.env`:

   ```env
   MANGGDB_BACKUP_DISKS=manggdb-gdrive,local
   ```

Akses yang diminta adalah `drive.file`: package hanya bisa melihat file yang dibuatnya sendiri, bukan isi Drive kamu yang lain. Folder `MANGGDB_BACKUP_PATH` dibuat otomatis di My Drive.

Mau memakai folder yang sudah ada (dengan ID folder)? Jalankan `gdrive-auth --full-access`, lalu isi "ID folder" di panel. Akses ini mencakup seluruh Drive, jadi pakai hanya bila perlu.

Tanpa panel, kamu bisa mendaftarkan disk sendiri di `config/filesystems.php`:

```php
'gdrive' => [
    'driver' => 'manggdb-google',
    'client_id' => env('GOOGLE_DRIVE_CLIENT_ID'),
    'client_secret' => env('GOOGLE_DRIVE_CLIENT_SECRET'),
    'refresh_token' => env('GOOGLE_DRIVE_REFRESH_TOKEN'),
    'folder_id' => env('GOOGLE_DRIVE_FOLDER_ID'), // opsional
],
```

## 8. Panel web

Alamat bawaan: `https://domain-kamu.com/manggdb-backup` (ganti dengan `MANGGDB_BACKUP_PANEL_PATH`).

Panel berdiri sendiri: tidak memakai login user aplikasi, tidak butuh Livewire, Tailwind, Bootstrap, atau npm, dan otomatis mengikuti mode terang/gelap perangkat.

### Masuk

Masukkan password panel dari `manggdb-backup:install`. Salah 5 kali, login dikunci 15 menit untuk alamat IP itu. Sesi berakhir setelah 30 menit tidak aktif.

### Ringkasan

- Status backup terakhir di bagian atas, dengan tombol **Backup sekarang**. Backup berjalan setelah halaman terkirim, jadi tidak perlu menunggu cron. Halaman memperbarui diri sampai backup selesai.
- Daftar hal yang perlu perhatian: belum ada password backup, cron belum berjalan, backup terakhir gagal, dan lain-lain.
- Jadwal backup berikutnya per database.
- Riwayat backup, 20 per halaman.

### Mengunduh backup

1. Klik **Unduh** di baris riwayat.
2. Pilih tujuan simpan (bila backup ada di beberapa tempat) dan masukkan **PIN unduh**.
3. File langsung terunduh.

Keamanan unduhan:

- PIN diminta di setiap unduhan, walau sudah login.
- File dialirkan langsung oleh aplikasi. Tidak ada link file, link S3, atau link Drive yang tampil, jadi tidak ada link yang bisa disalin atau dibagikan.
- PIN salah 5 kali: unduhan dikunci 15 menit.
- Setiap unduhan tercatat (waktu, file, alamat IP) dan terlihat di menu Keamanan.

### Pengaturan

Semua yang ada di `.env` bisa diatur di sini: database, jam, tujuan simpan, folder, password backup, tabel, aturan simpan, email, kredensial S3 dan Google Drive. Nilai rahasia disimpan terenkripsi dengan `APP_KEY`. Kolom rahasia yang dikosongkan tetap memakai nilai lama. Tombol **Uji tujuan simpan** menulis, membaca, dan menghapus satu file kecil di setiap tujuan.

Bila `APP_KEY` aplikasi diganti, pengaturan rahasia tidak bisa dibaca lagi. Panel akan memberi tahu, dan kamu tinggal mengisinya ulang.

### Keamanan

- Ganti password panel (sesi di perangkat lain otomatis keluar).
- Ganti PIN unduh (perlu password panel).
- Daftar unduhan terakhir.
- Matikan panel.

### Menyalakan, mematikan, dan lupa password

Dari server:

```bash
php artisan manggdb-backup:panel off        # alamat panel jadi "tidak ditemukan"
php artisan manggdb-backup:panel on
php artisan manggdb-backup:panel status
php artisan manggdb-backup:panel password   # lupa password panel
php artisan manggdb-backup:panel pin        # lupa PIN
```

Mematikan panel tidak menghentikan backup otomatis. Panel yang dimatikan dari halaman Keamanan hanya bisa dinyalakan lagi dari server. Untuk menutup panel secara permanen di satu server, isi `MANGGDB_BACKUP_PANEL=false`.

### Mengubah tampilan

```bash
php artisan vendor:publish --tag=manggdb-backup-views
```

View tersalin ke `resources/views/vendor/manggdb-backup`.

## 9. Restore

Restore **mengganti isi database**. Bila bisa, coba dulu ke database lain dengan `--to`.

### Dari backup terbaru

```bash
php artisan manggdb-backup:restore --wipe
```

- `--wipe` menghapus semua tabel di database tujuan dulu. Tanpa `--wipe`, restore ditolak bila database tujuan tidak kosong.
- Kamu akan diminta konfirmasi. Di `APP_ENV=production` kamu juga diminta mengetik nama database.
- Password diambil dari `MANGGDB_BACKUP_PASSWORD`, atau ditanyakan bila kosong.
- Sebelum menghapus apa pun, package membaca seluruh file backup (password, gzip utuh, checksum sama dengan catatan saat backup dibuat) dan memastikan program `mysql`/`psql` bisa login ke database tujuan. File rusak atau terpotong ditolak sebelum database disentuh.
- PostgreSQL: penghapusan isi lama dan restore berjalan dalam satu transaksi. Kalau ada error, database tujuan kembali seperti sebelum restore. Yang dihapus `--wipe`: tabel, view, sequence, function, procedure, dan type di schema `public`, serta schema lain milik user database itu. Objek milik extension tidak disentuh.
- MySQL/MariaDB tidak bisa dibatalkan di tengah jalan. Kalau restore gagal di tengah file, database tujuan berisi sebagian. Karena itu, coba dulu ke database kosong dengan `--to`.
- `DEFINER=user@host` dibuang dari view, trigger, procedure, dan event, saat backup maupun saat restore. Restore bisa dilakukan user database biasa (hosting) tanpa hak SUPER.

### Pilihan lain

```bash
# Lihat daftar backup dulu
php artisan manggdb-backup:list

# File tertentu, dari disk tertentu
php artisan manggdb-backup:restore 2026-12-04_02-00-00_app.sql.gz.zip --disk=s3 --wipe

# Ke database lain (misalnya database staging kosong)
php artisan manggdb-backup:restore --to=mysql_staging

# Dari file yang sudah diunduh ke server
php artisan manggdb-backup:restore --local=/home/user/2026-12-04_02-00-00_app.sql.gz.zip --wipe

# Tanpa pertanyaan (untuk skrip)
php artisan manggdb-backup:restore --wipe --force --password="password-backup"
```

### Restore manual tanpa package

File backup adalah SQL biasa yang dikompres, jadi bisa dibuka di mana saja:

```bash
# Bila berpassword, buka zip dulu (7-Zip, Keka, WinRAR, atau):
7z x 2026-12-04_02-00-00_app.sql.gz.zip

# MySQL / MariaDB
gunzip -c 2026-12-04_02-00-00_app.sql.gz | mysql -u user -p nama_database

# PostgreSQL
gunzip -c 2026-12-04_02-00-00_app.sql.gz | psql -U user -d nama_database
```

Di hosting tanpa akses terminal: ekstrak sampai jadi file `.sql`, lalu impor lewat phpMyAdmin (untuk file besar, pakai fitur impor bertahap dari penyedia hosting).

## 10. Uji restore otomatis (verify)

Backup yang belum pernah dicoba di-restore belum bisa dianggap aman. `verify` me-restore backup terbaru ke database uji yang kosong, menghitung tabel dan barisnya, lalu mengosongkan database uji lagi.

1. Buat database kosong khusus uji, misalnya `app_verify`, dengan user yang sama.
2. Di `config/database.php`, salin blok koneksi `mysql` (atau `pgsql`) menjadi koneksi baru dan ganti nama databasenya:

   ```php
   'mysql_verify' => [
       'driver' => 'mysql',
       'host' => env('DB_HOST', '127.0.0.1'),
       'port' => env('DB_PORT', '3306'),
       'database' => env('DB_VERIFY_DATABASE', 'app_verify'),
       'username' => env('DB_USERNAME', 'root'),
       'password' => env('DB_PASSWORD', ''),
       'charset' => 'utf8mb4',
       'collation' => 'utf8mb4_unicode_ci',
       'prefix' => '',
   ],
   ```

3. Isi `.env`:

   ```env
   MANGGDB_BACKUP_VERIFY_CONNECTION=mysql_verify
   ```

4. Jalankan:

   ```bash
   php artisan manggdb-backup:verify
   ```

Aplikasi yang membackup MySQL dan PostgreSQL sekaligus: buat satu database uji untuk masing-masing dan isi keduanya, pisah koma (`MANGGDB_BACKUP_VERIFY_CONNECTION=mysql_verify,pgsql_verify`). Setiap backup diuji ke koneksi uji yang jenis databasenya sama.

Hasilnya tercatat di riwayat panel ("Lulus uji restore" / "Gagal uji restore"). Verify menolak berjalan bila koneksi uji memakai nama database yang sama dengan database asli.

**Isi database uji dihapus setiap kali verify berjalan. Jangan pernah isi dengan database asli.**

Jadwalkan seminggu sekali di `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('manggdb-backup:verify')->weeklyOn(0, '04:00');
```

Bila saat itu backup sedang berjalan, verify menunggu sampai backup selesai (paling lama 10 menit, ubah dengan `--wait=` dalam detik). Bila tetap gagal, alasannya ditulis ke log aplikasi (`storage/logs/laravel.log`). `clean` juga begitu.

## 11. Email pemberitahuan

```env
MANGGDB_BACKUP_NOTIFY_MAIL=admin@contoh.com,it@contoh.com
MANGGDB_BACKUP_NOTIFY_SUCCESS=false
```

Email memakai pengaturan email aplikasi (`MAIL_MAILER`, `MAIL_HOST`, dan seterusnya). Bila email gagal terkirim, backup tetap dianggap berhasil dan kegagalan email dicatat di log Laravel.

## 12. Shared hosting

### Memasang di hosting tanpa `proc_open`

Banyak shared hosting mematikan `proc_open`. Periksa dengan:

```bash
php -r 'var_dump(function_exists("proc_open"));'
```

Bila hasilnya `false`, Composer tidak bisa menjalankan skrip otomatis Laravel. Lewati skripnya lalu jalankan sendiri:

```bash
composer require manggcen/manggdb-backup --no-scripts
php artisan package:discover
php artisan manggdb-backup:install
```

Bila paket dipasang dari `composer.lock` saat deploy: `composer install --no-scripts`, `php artisan package:discover`, lalu `php artisan migrate --force`. Setelah mengubah `.env` di server yang memakai config cache, jalankan `php artisan optimize`.

Selebihnya package menyesuaikan sendiri: database dibackup dengan dump PHP murni, dan jadwal berjalan di dalam `schedule:run`.

### Skrip deploy yang menjalankan `chmod`

File backup lokal ditulis dengan izin 0600. Skrip deploy yang menjalankan `chmod` ke seluruh `storage` membuka izin itu lagi. Kecualikan folder backup, misalnya:

```bash
find storage -path storage/app/private -prune -o -type f -exec chmod 664 {} +
```

### MariaDB di hosting

Hosting sering memakai MariaDB walaupun `.env` berisi `DB_CONNECTION=mysql`. `manggdb-backup:check` menampilkan server yang sebenarnya. Backup menyesuaikan sendiri, tetapi uji juga aplikasinya di MariaDB: sebagian query yang diterima MySQL ditolak MariaDB, misalnya `GROUP BY` dengan mode `ONLY_FULL_GROUP_BY`.

### Daftar cek

Daftar cek sebelum memasang di shared hosting:

| Cek | Bila tidak tersedia |
|---|---|
| PHP 8.2+, ekstensi `zlib`, `pdo` | Package tidak bisa dipasang. Minta upgrade PHP. |
| Ekstensi `zip` dengan AES | Backup tidak bisa diberi password. `check` akan memberi tahu. |
| `proc_open` aktif | MySQL/MariaDB otomatis memakai dump PHP murni, dan backup terjadwal berjalan di dalam proses `schedule:run` (tugas terjadwal lain di menit itu menunggu sampai backup selesai). PostgreSQL tidak bisa dibackup. Restore dan verify tidak bisa dari server. |
| `mysqldump` ada | Otomatis memakai dump PHP murni (lebih lambat untuk database besar, hasil sama). |
| Cron | Pakai URL pemicu ([bagian 5](#5-hosting-tanpa-cron-url-pemicu)). |
| Batas waktu eksekusi | Backup lewat cron/CLI tidak kena batas waktu web. Lewat URL pemicu atau tombol panel, package meminta waktu tanpa batas, tetapi sebagian hosting tetap memotong proses panjang. Untuk database besar, pakai cron. |
| Ruang disk | Butuh ruang sementara kira-kira sebesar hasil backup terkompres di `storage/app/manggdb-backup-temp`. |

Jalankan `php artisan manggdb-backup:check` (atau minta penyedia hosting menjalankannya) untuk melihat semuanya sekaligus.

## 13. Pemecahan masalah

**Catatan "Tabel bukan InnoDB tidak ikut snapshot"**
Backup dibuat dari satu snapshot transaksi, jadi semua tabel InnoDB konsisten satu sama lain walau aplikasi tetap menulis. Tabel MyISAM, Aria, atau MEMORY tidak ikut snapshot: bila ditulis saat backup berjalan, isinya bisa setengah berubah. Ubah ke InnoDB (`ALTER TABLE nama ENGINE=InnoDB;`), atau jadwalkan backup saat sepi.

**`pg_dump versi X lebih lama dari server PostgreSQL Y`**
Pasang `postgresql-client-Y` (lihat [Syarat](#2-syarat)). Bila sudah terpasang di lokasi tak biasa, isi `MANGGDB_BACKUP_PG_DUMP_PATH`.

**`proc_open dimatikan`**
Minta penyedia hosting mengaktifkan `proc_open`. Untuk MySQL, backup tetap jalan dengan dump PHP murni.

**`Backup diberi password, tetapi ekstensi PHP zip ... tidak mendukung AES-256`**
Pasang ekstensi `zip` yang dibangun dengan libzip 1.2 ke atas (paket `php8.x-zip` di Ubuntu sudah mendukung). Backup sengaja dibatalkan supaya tidak tersimpan tanpa password.

**Restore MySQL gagal: `GTID_PURGED cannot be changed`**
File itu dibuat oleh versi lama package atau alat lain. Backup dari package ini sudah tanpa GTID. Hapus baris `SET @@GLOBAL.GTID_PURGED=...` di file SQL, lalu restore lagi.

**`Authentication plugin 'mysql_native_password' cannot be loaded` (error 2059)**
Program klien MySQL 9 ke atas dipakai ke server MariaDB (atau MySQL lama). Backup tetap jalan karena package otomatis pindah ke dump PHP murni, dan `check` memberi PERHATIAN. Restore dan verify butuh klien yang cocok: pasang `mariadb-client` (berisi `mariadb-dump` dan `mariadb`), atau arahkan `MANGGDB_BACKUP_MYSQLDUMP_PATH` dan `MANGGDB_BACKUP_MYSQL_PATH` ke program yang cocok. Restore selalu mencoba login dulu sebelum menghapus tabel, jadi database tujuan tidak tersentuh bila kliennya tidak cocok.

**Restore MySQL/MariaDB gagal: `max_allowed_packet` atau `Lost connection` / `server has gone away`**
Ada baris (biasanya kolom BLOB berisi file) yang lebih besar dari batas paket server tujuan. Bawaan MariaDB 16 MB, MySQL 64 MB. Naikkan di server tujuan, mis. `max_allowed_packet = 256M` di bagian `[mysqld]`, restart, lalu ulangi restore. Backup tidak terpengaruh: package sudah memakai batas 1 GB saat dump.

**Restore/verify MySQL gagal: `ERROR 1419 ... You do not have the SUPER privilege and binary logging is enabled`**
Server MySQL memakai binary log (bawaan MySQL 8 ke atas di banyak VPS), sehingga membuat trigger atau function butuh hak SUPER. Backup tidak terpengaruh, tapi restore oleh user database biasa ditolak. `check` sudah memperingatkan ini sebelum kejadian. Perbaiki sekali di server tujuan sebagai root:

```sql
SET PERSIST log_bin_trust_function_creators = 1;   -- MySQL 8+
SET GLOBAL log_bin_trust_function_creators = 1;    -- MariaDB, lalu tulis juga di my.cnf bagian [mysqld]
```

Di hosting yang tidak memberi akses root, minta penyedia hosting mengaturnya.

**`Adapter S3 belum terpasang`**
Jalankan `composer require league/flysystem-aws-s3-v3 "^3.0"` di aplikasi, lalu `manggdb-backup:check` lagi.

**`File kunci ... tidak bisa dibuka (izin ditolak)`**
Cron, web server, dan perintah artisan berjalan sebagai user berbeda, misalnya cron sebagai `root` dan web server sebagai `www-data`. Jalankan cron sebagai user web server (`crontab -u www-data -e`), atau beri izin tulis ke `storage/app/manggdb-backup/lock` untuk keduanya. Panel juga memberi peringatan bila ada backup yang antri lebih dari 3 menit.

**Riwayat menunjukkan "Sebagian"**
Backup tersimpan di sebagian tujuan. Keterangannya menyebut tujuan yang gagal dan alasannya. Perbaiki tujuannya (cek dengan tombol **Uji tujuan simpan** di Pengaturan); file yang sama disusulkan otomatis.

**Restore ditolak: `checksum beda` atau `File backup terpotong`**
File di tujuan itu rusak. Pilih backup lain (`manggdb-backup:list`) atau ambil dari tujuan lain dengan `--disk`.

**Restore ditolak: `Database tujuan tidak kosong`**
Tambahkan `--wipe`, atau restore ke database kosong dengan `--to`.

**Google Drive: `Login Google Drive gagal: Token has been expired or revoked`**
Biasanya karena OAuth consent screen masih **Testing** (token habis setelah 7 hari) atau akses dicabut dari akun Google. Ubah ke **In production** lalu jalankan `manggdb-backup:gdrive-auth` lagi.

**Panel menampilkan 404**
Panel belum diinstal (`manggdb-backup:install`), dimatikan (`manggdb-backup:panel on`), atau `MANGGDB_BACKUP_PANEL=false`. Cek dengan `manggdb-backup:panel status`.

**Panel: "Sebagian pengaturan tidak bisa dibaca karena APP_KEY aplikasi berganti"**
Isi ulang kolom rahasia (password backup, kredensial S3/Drive) di Pengaturan.

**Backup otomatis tidak jalan**
Jalankan `manggdb-backup:check`. Bagian Jadwal menunjukkan kapan scheduler terakhir menjalankan tick. Pastikan cron `schedule:run` terpasang untuk user yang benar dan path aplikasinya tepat.

**Riwayat menunjukkan "Proses backup terputus"**
Proses backup mati di tengah jalan (server mati, kehabisan memori, di-kill). Backup terjadwal akan dicoba lagi otomatis.

## 14. Daftar perintah

| Perintah | Fungsi |
|---|---|
| `manggdb-backup:install` | Pasang tabel, buat password panel dan PIN unduh. |
| `manggdb-backup:check` | Periksa kesiapan server. |
| `manggdb-backup:run [--connection=]` | Backup sekarang. |
| `manggdb-backup:list [--disk=] [--connection=]` | Daftar file backup. |
| `manggdb-backup:restore [file] [--connection=] [--to=] [--disk=] [--local=] [--password=] [--wipe] [--force]` | Restore. |
| `manggdb-backup:verify [--connection=] [--disk=]` | Uji restore ke database uji. |
| `manggdb-backup:clean [--connection=]` | Hapus backup lama sesuai aturan simpan. |
| `manggdb-backup:panel on\|off\|status\|password\|pin` | Kelola panel. |
| `manggdb-backup:gdrive-auth [--full-access]` | Hubungkan Google Drive. |
| `manggdb-backup:tick` | Dijalankan scheduler setiap menit, tidak perlu dipanggil manual. |
