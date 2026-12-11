# Changelog

## v0.3.5 - 2026-12-12

- `verify` dan `clean` yang dijadwalkan tepat di awal menit (misalnya `dailyAt('03:00')`) tidak lagi gagal acak. Sebelumnya keduanya berebut kunci dengan `tick` yang berjalan di menit yang sama, lalu langsung berhenti tanpa catatan di riwayat. Sekarang keduanya menunggu backup yang sedang berjalan sampai 10 menit (`--wait=` untuk mengubahnya). Bila tetap gagal, alasannya ditulis ke log aplikasi.

## v0.3.4 - 2026-12-12

- Backup otomatis jalan di hosting yang mematikan `proc_open`: tick dijalankan di dalam proses `schedule:run`. Sebelumnya scheduler gagal setiap menit dan backup terjadwal tidak pernah berjalan.
- `check` menandai `proc_open` yang dimatikan sebagai PERHATIAN, bukan GAGAL, karena MySQL/MariaDB tetap bisa dibackup.
- Server database dideteksi langsung (MySQL, MariaDB, atau PostgreSQL beserta versinya) dan ditampilkan di `install`, `check`, dan panel. Server MariaDB yang dipakai lewat driver `mysql` otomatis memakai `mariadb-dump`/`mariadb` bila ada.
- `install` menampilkan apa yang terdeteksi di server dan cara backup yang akan dipakai.
- Panel membedakan **S3 dari panel ini** (`manggdb-s3`) dan **S3 dari file .env** (`s3`), menyebut penyedianya (AWS asli, IDCloudHost, dan lain-lain), dan memuat isian untuk tiap penyedia. Tujuan yang belum diatur tidak bisa dipilih, dan pesan gagalnya menyebut isian yang kurang.
- S3 dan Google Drive dari panel bisa diisi dan dicentang dalam sekali simpan.
- `check` memperingatkan bila file backup lokal bisa dibaca user lain, misalnya setelah `chmod` di skrip deploy.
- File kunci dan penanda jadwal pindah ke `storage/app/manggdb-backup`, supaya tidak terhapus `git clean` saat deploy. File lama `storage/framework/manggdb-backup.*` boleh dihapus.

## v0.3.3 - 2026-12-06

- Aplikasi yang membackup MySQL dan PostgreSQL sekaligus bisa menguji keduanya: `MANGGDB_BACKUP_VERIFY_CONNECTION` boleh berisi beberapa koneksi uji dipisah koma, dan setiap backup diuji ke koneksi yang jenisnya sama. Sebelumnya `verify` selalu gagal untuk salah satunya (SL4).

## v0.3.2 - 2026-12-06

Hasil uji di server Linux sungguhan (MySQL 8.4 dengan binary log, Laravel 13 baru dipasang).

- `check` memperingatkan bila server MySQL memakai binary log dan user database tidak bisa membuat trigger/function, karena restore akan gagal dengan ERROR 1419. Pesan gagal restore/verify menjelaskan cara memperbaikinya (SL3).
- `install --no-interaction` tanpa `--password`/`--pin` menyebut opsi yang dibutuhkan, bukan gagal dengan pesan password terlalu pendek (SL1).
- Disk S3 tanpa adapter terpasang memberi perintah `composer require league/flysystem-aws-s3-v3`, bukan `Class ... not found` (SL2).

## v0.3.1 - 2026-12-06

Perbaikan hasil audit menyeluruh dan uji dengan S3 serta Google Drive sungguhan.

- Restore PostgreSQL `--wipe`: penghapusan isi lama sekarang di transaksi yang sama dengan restore, dan ikut menghapus function, procedure, domain, serta schema lain milik user. Restore yang gagal tidak lagi meninggalkan database kosong, dan verify bisa diulang (RS1, RS2, VF1).
- Restore dan verify membaca seluruh file (gzip utuh, checksum sama dengan catatan backup) sebelum database disentuh (RS5).
- `DEFINER=user@host` dibuang dari hasil `mysqldump` dan saat restore, jadi restore oleh user database biasa tidak gagal dengan error 1227 (RS4).
- Mengembalikan riwayat backup dan pengaturan panel setelah restore tahan terhadap kolom yang berbeda antar versi (RS3).
- Koneksi yang memakai `url` / `DB_URL` dibackup dari server yang benar (BK1).
- Status baru **sebagian**: bila satu tujuan simpan gagal, file yang sama disusulkan setelah jeda coba ulang, tanpa dump baru. Aturan simpan tetap berjalan, dan file bisa diunduh dari tujuan yang berhasil. Migrasi mengubah riwayat lama yang tersimpan sebagian (JD3, PN3).
- File setengah jadi di tujuan yang gagal dihapus (BK2). Pesan gagal S3/Google Drive dan tombol Uji tujuan simpan menyebut alasannya (TS1).
- File kunci yang tidak bisa dibuka dilaporkan sebagai masalah izin, bukan "sedang berjalan". Panel memperingatkan backup yang antri lebih dari 3 menit (JD2).
- "Backup otomatis berikutnya" memperhitungkan coba ulang setelah gagal (JD1).
- Pengaturan: tujuan S3 yang kolomnya dikosongkan ditolak; mengosongkan semua kolom S3/Drive menghapus kredensialnya (PN1, PN2).
- `install` melengkapi PIN dan menyalakan panel bila password sudah dibuat lewat `panel password` (PI1).
- Dump yang gagal di tengah tidak meninggalkan file gzip terbuka.

- EVENT MySQL/MariaDB ikut dibackup dan direstore. Tanpa hak EVENT, backup tetap jalan dan riwayat memberi catatan (BK3).
- Dump PHP menyimpan SEQUENCE MariaDB (BK4).
- `MANGGDB_BACKUP_PANEL_PATH` kosong tidak lagi membuat panel hilang (PN4).
- Baris berisi BLOB besar: `mariadb-dump` tidak lagi putus di baris di atas 16 MB, dump PHP membaca BLOB/TEXT besar per 4 MB sehingga memori tidak bergantung pada ukuran data (BLOB 100 MB bisa di `memory_limit` 128M), dan restore tidak menampung baris data di memori (BK5, BK7, BK8).
- Restore tidak lagi mengubah isi data yang kebetulan berisi teks `DEFINER=...` (BK6).
- Restore dan verify data yang sangat mudah dimampatkan tidak lagi kehabisan memori (RS7).
- Pesan restore gagal tidak lagi berisi data mentah, dan memberi petunjuk bila `max_allowed_packet` server tujuan terlalu kecil (RS6).
- `check` memeriksa file kunci dan menyebut alasan tujuan simpan yang gagal (PI2, TS2).
- File backup di disk lokal hanya bisa dibaca pemiliknya (0600), aman di hosting bersama (SC1).
- Riwayat dan `check` memberi tahu bila ada tabel bukan InnoDB (MyISAM dsb.) yang tidak ikut snapshot (BK9).
- Upload multipart S3 yang gagal dibatalkan, jadi potongan file yang tidak terlihat tidak menumpuk dan tidak ditagih (TS3). Pesan gagal upload diringkas jadi satu baris (TS4).
- Pesan Google Drive menjelaskan akses dicabut/kedaluwarsa (`invalid_grant`) dan Client ID/secret salah. Tutorial Google Drive mengikuti tampilan Google Cloud terbaru (status Testing, Test users, Add secret).
- Setelah upgrade, backup lama yang tujuan gagalnya sudah dicabut dari pengaturan tidak lagi disebut "disusulkan" (JD4).

## v0.3.0 - 2026-12-05

Rilis pertama di Packagist. Berisi semua isi v0.1 dan v0.2 di bawah, yang tidak dirilis terpisah.

- Panel web mandiri di `/manggdb-backup`: tanpa Livewire/Tailwind/Bootstrap/npm, mengikuti mode terang/gelap.
- Password panel dan PIN unduh dibuat lewat `manggdb-backup:install`; instalasi ulang tidak mengganti pemilik.
- Panel bisa dinyalakan/dimatikan (`manggdb-backup:panel on|off`, halaman Keamanan, `MANGGDB_BACKUP_PANEL`).
- Unduh backup wajib PIN, file dialirkan tanpa link yang terlihat, dicatat di tabel `manggdb_backup_downloads`.
- Batas percobaan login dan PIN, sesi berakhir saat tidak aktif atau saat password diganti.
- Pengaturan dari panel (jadwal, tujuan, folder, password backup, tabel, aturan simpan, email, S3, Google Drive) disimpan di `manggdb_backup_settings`, nilai rahasia terenkripsi.
- Tombol "Backup sekarang" berjalan tanpa menunggu cron.
- Ringkasan menampilkan keadaan backup (berhasil, gagal beserta penyebabnya, terlambat, berjalan) dan strip 30 hari per database.
- Pengaturan punya daftar bagian di layar lebar dan tombol simpan yang selalu terlihat.
- Restore dan verify mencoba login dengan `mysql`/`psql` sebelum menghapus tabel, jadi database tidak dikosongkan bila programnya tidak bisa dipakai.
- Mode `auto`: bila `mysqldump` tidak bisa login ke server (misalnya klien MySQL 9 ke MariaDB), backup pindah ke dump PHP murni. `check` mencoba login sungguhan.
- Diuji di MariaDB 11.8 dengan `mariadb-dump`/`mariadb` saja, dan di PHP 8.2 sampai 8.5.

## v0.2 (bagian dari v0.3.0)

- `manggdb-backup:restore`: dari disk atau file lokal, ke koneksi lain, berpassword, dengan pengaman `--wipe` dan konfirmasi.
- `manggdb-backup:verify`: uji restore ke database uji lalu dikosongkan lagi; hasil tercatat di log.
- Dump PHP murni untuk MySQL/MariaDB bila `mysqldump` atau `proc_open` tidak tersedia (`MANGGDB_BACKUP_DUMPER`).
- URL pemicu bertoken untuk hosting tanpa cron.
- Disk Google Drive (`driver: manggdb-google`) tanpa google/apiclient, plus `manggdb-backup:gdrive-auth`.
- `mysqldump` dijalankan dengan `--set-gtid-purged=OFF` supaya hasilnya bisa di-restore ke server lain.

## v0.1 (bagian dari v0.3.0)

- Backup MySQL/MariaDB (`mysqldump`/`mariadb-dump`) dan PostgreSQL (`pg_dump`), dialirkan langsung ke gzip.
- Password opsional: zip AES-256.
- Simpan ke satu atau beberapa disk Laravel, ukuran dicek setelah upload.
- Jadwal harian dengan backup susulan dan jeda coba ulang, kunci `flock`.
- Tabel dikecualikan penuh atau struktur saja.
- Aturan simpan harian/mingguan/bulanan dan batas ukuran.
- Log di tabel `manggdb_backup_logs`, email opsional saat gagal.
- Perintah `run`, `tick`, `list`, `clean`, `check`.
