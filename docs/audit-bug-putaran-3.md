# Audit bug putaran 3, manggdb-backup v0.3.1 (belum dirilis)

Tanggal: 2026-12-05. Isi: tinjau ulang semua perubahan putaran 1 dan 2, data besar (300 ribu baris + BLOB 30 MB),
dan perintah `check`. Atas perintah user, temuan langsung diperbaiki di putaran yang sama.

Hasil: 8 bug (5 Tinggi, 1 Sedang, 2 Rendah), semua diperbaiki. Tidak ada keputusan baru.
Dua di antaranya (BK5, BK6) berasal dari perbaikan putaran 1, jadi belum pernah ada di versi rilis.

## Lingkungan

- Mac: PHP 8.4 dan 8.5, Laravel 13, MySQL 9, PostgreSQL 17.
- Container Linux: PHP 8.4 (`memory_limit` 128M bawaan), MariaDB 11.8 dengan `mariadb-dump`/`mariadb`.
- Uji data besar: `vendor/bin/phpunit --group=audit-besar -d memory_limit=512M` (sekitar 25 detik, tidak ikut suite bawaan).

## Bug

| ID | Tingkat | Apa yang salah | Dampak | Ada di v0.3.0? |
|---|---|---|---|---|
| BK5 | Tinggi | Penyaring DEFINER (perbaikan RS4) menampung satu baris SQL utuh di memori. Baris INSERT berisi BLOB 50 MB menghabiskan `memory_limit` 128M. | Restore dan verify berhenti dengan fatal error. | Tidak |
| BK6 | Tinggi | Penyaring DEFINER juga mengubah baris data dump PHP (diawali `(`, bukan `INSERT INTO`). Teks `DEFINER=x@y` di isi tabel ikut terhapus saat restore. | Isi data berubah tanpa pesan. Jarang terjadi (isi harus memuat teks itu), tetapi data hasil restore berbeda dari aslinya. | Tidak |
| BK7 | Tinggi | Dump PHP menyalin satu baris berkali-kali (data, hex, baris, gabungan INSERT). BLOB 30 MB butuh 210 MB memori. | Hosting tanpa `mysqldump` dengan `memory_limit` 128M/256M gagal backup bila ada file besar di database. | Ya |
| BK8 | Tinggi | `mariadb-dump` memakai `max_allowed_packet` klien bawaan 16 MB. Baris di atas itu membuat dump putus (`Error 2013: Lost connection`). | Database MariaDB yang menyimpan file di atas 16 MB tidak pernah bisa dibackup dengan `mariadb-dump`. | Ya |
| RS7 | Tinggi | File backup dibaca per 64 KB, tetapi data yang sangat mudah dimampatkan (isi berulang) mengembang ~1000x, jadi satu potongan bisa 64 MB dan disalin lagi. Sama di `verifyGzip` setelah backup. | Restore dan verify kehabisan memori di 128M. Ditemukan saat suite MariaDB berjalan dengan BLOB 20 MB tertinggal di database uji. | Ya |
| RS6 | Sedang | Klien `mariadb` mencetak ulang perintah yang gagal, termasuk isi BLOB. Teks itu masuk ke pesan error, riwayat, dan email. | Riwayat dan email berisi data mentah (bisa data pribadi) dan tidak terbaca. | Ya |
| TS2 | Rendah | `check` memakai disk biasa (`throw` false), jadi Google Drive dengan token dicabut hanya tampil GAGAL tanpa alasan. Riwayat dan panel sudah menyebut alasan (TS1). | Pengguna tidak tahu harus login ulang ke Google. | Ya |
| PI2 | Rendah | `check` tidak memeriksa file kunci. Masalah izin cron/web server (root vs www-data) baru ketahuan saat backup pertama gagal. | Butuh satu kali gagal sebelum ketahuan. | Ya |

## Perbaikan

| ID | Perbaikan | Test regresi |
|---|---|---|
| BK5 | Baris data diteruskan langsung tanpa ditampung; baris lain di atas 1 MB juga diteruskan. | `test_bk5_...` (memori < 8 MB untuk baris 50 MB) |
| BK6 | Hanya baris DDL yang disaring: diawali `CREATE` atau `/*!`. | `DefinerFilterTest::test_bk6_...` |
| BK7 | Nilai BLOB/TEXT di atas 4 MB dibaca per 4 MB dengan `SUBSTRING` (lewat primary key, di transaksi yang sama) dan langsung ditulis. Potongan TEXT ditulis sebagai string berdampingan (`'a' 'b'`). Tabel tanpa primary key: baris ditulis per potongan, tetapi tetap dibaca utuh dari PDO. Memori turun dari 210 MB ke 23 MB untuk BLOB 30 MB; BLOB 100 MB bisa dibackup dan direstore dengan `memory_limit` 128M (puncak 52 MB). | `DataBesarAuditTest` (batas 48 MB, TEXT multibyte 20 MB berisi kutip dan backslash, tabel tanpa primary key) |
| BK8 | `--max-allowed-packet=1G` untuk program dump dan klien restore. | `DataBesarAuditTest@mysqldump` di MariaDB |
| RS7 | File dibaca per 8 KB, jadi satu potongan paling besar ~8 MB. | `test_rs7_...` (limit 128M setara; gagal di kode lama) |
| RS6 | Dari stderr hanya diambil baris `ERROR ...`; karakter kontrol dibuang. Bila penyebabnya paket terlalu besar, pesan menyarankan menaikkan `max_allowed_packet` server tujuan. Tutorial bagian 13 diberi entri baru. | `test_rs6_...`, dicoba juga ke MariaDB dengan batas 16 MB |
| TS2 | `check` memakai `Disks::strict`. | `test_ts2_...` |
| PI2 | `check` mencoba membuka file kunci dan melaporkan masalah izin. | `test_pi2_...` |

## Data besar (lulus setelah perbaikan)

300.000 baris + 1 BLOB 30 MB (acak, tidak bisa dimampatkan), backup lalu restore ke database lain, isi dibandingkan
dengan checksum yang dihitung sebelum backup.

| Database | Dumper | Backup | Memori PHP | Restore | Hasil |
|---|---|---|---|---|---|
| MySQL 9 | mysqldump | 2,4 dtk | 6 MB | 3,4 dtk | sama |
| MySQL 9 | PHP | 3,2 dtk | 23 MB (sebelumnya 210 MB) | 4,7 dtk | sama |
| MariaDB 11.8 | mariadb-dump | 2,8 dtk | 6 MB | 2,8 dtk | sama (sebelumnya gagal, BK8) |
| MariaDB 11.8 | PHP | 3,6 dtk | 23 MB | 3,8 dtk | sama |
| PostgreSQL 17 | pg_dump | 2,5 dtk | 0,5 MB | 1,3 dtk | sama |

Restore memakai memori PHP di bawah 13 MB. Data uji terakhir ditambah TEXT multibyte 20 MB dan tabel tanpa primary key.

## Hasil test

- Mac PHP 8.4 dan 8.5: 139 lulus (2 dilewati: BK4 khusus MariaDB). `audit-besar`: 5 lulus.
- MariaDB 11.8 (container): 139 lulus (28 dilewati: khusus PostgreSQL dan uji izin yang tidak berlaku untuk root).
  `audit-besar` MySQL: 4 lulus.
- Helper test `TestCase::readBackup()` membaca seluruh dump ke memori. Sekarang dibatasi 32 MB: bila database uji
  berisi sisa data besar, test gagal dengan pesan "kosongkan dulu", bukan fatal error.

## Batas yang tetap ada

- Restore baris yang lebih besar dari `max_allowed_packet` **server tujuan** tetap gagal (sama seperti `mysqldump`
  biasa). Package memberi petunjuk di pesan error.
- Dump PHP untuk tabel **tanpa primary key** tetap membaca satu baris utuh dari PDO (sekitar 2x ukuran baris).
- Membaca per potongan mengulang pembacaan nilai di server untuk tiap 4 MB. Untuk nilai ratusan MB, dump PHP jadi
  lebih lambat; `mysqldump`/`mariadb-dump` tetap pilihan utama bila tersedia.

## Belum diuji

- Google Drive sungguhan (butuh login akun Google pemilik), AWS S3 asli, Cloudflare R2.
- Database di atas 1 GB dan unduhan panel untuk file sebesar itu.

## Tambahan: keamanan dan optimasi (2026-12-05)

| ID | Tingkat | Temuan | Perbaikan | Test |
|---|---|---|---|---|
| SC1 | Rendah | File backup di disk lokal ditulis 0644. Folder di atasnya 0700, jadi belum terbaca user lain, tetapi bergantung pada izin folder. | Disk lokal ditulis dengan visibility private (0600). S3/Drive tidak diberi ACL (R2 menolak header ACL; bucket memang privat). | `KeamananFileTest::test_sc1_...` |
| BK9 | Sedang | Tabel MyISAM/Aria/MEMORY tidak ikut snapshot `--single-transaction` dan tidak ada pemberitahuan. | Catatan di riwayat backup dan PERHATIAN di `check`, dengan saran `ENGINE=InnoDB`. | `KeamananFileTest::test_bk9_...` |

Yang sudah aman tanpa perubahan: kredensial MySQL lewat file sementara 0600 (tidak terlihat di `ps`), folder
sementara 0700, file sementara dihapus walau backup gagal.

Kecepatan dump PHP per potongan: BLOB 60 MB, `mysqldump` 3,13 dtk vs dump PHP 3,28 dtk. Tidak perlu optimasi.

Regresi: Mac PHP 8.4 dan 8.5 141 lulus (2 dilewati, khusus MariaDB); `audit-besar` 5 lulus; sintaks semua file
lulus di PHP 8.2.


## Uji S3 sungguhan (2026-12-06)

Penyedia: layanan S3 kompatibel di Indonesia (bukan AWS), bucket milik pengembang, hanya di folder `manggdb-uji-real/`.
Aplikasi Laravel 13 sungguhan (`~/www/manggdb-test-app`), package dari repo lokal, backup berpassword (zip AES).
Data: 50.000 baris (teks multibyte) + lampiran BLOB 12,8 MB. Semua lulus, tidak ada bug baru.

- `check`: s3 bisa ditulis.
- Backup ke local + s3: ukuran dan SHA-256 di kedua tujuan sama dengan log.
- `list --disk=s3`, `restore --disk=s3 --to=mysql_verify`: jumlah baris, total, SHA-256 seluruh isi, dan SHA-256
  lampiran sama dengan database asli. `verify --disk=s3` LULUS (13 tabel, 50.008 baris).
- Aturan simpan: 40 backup palsu + 1 asli. Hitungan manual 26 disimpan, 15 dihapus; hasil sama di local dan s3,
  file lain di folder tidak disentuh.
- Secret salah: status Sebagian dengan alasan `SignatureDoesNotMatch`, `check` menyebut alasan yang sama. Tick
  sebelum jeda tidak melakukan apa-apa; setelah jeda, file yang sama disusulkan (checksum sama), tanpa dump baru.
- Panel lewat HTTP: login, unduh dari s3 dengan PIN benar (checksum sama dengan log, tercatat di riwayat unduhan),
  PIN salah ditolak.

Google Drive sungguhan: belum, menunggu user.

## Uji Google Drive sungguhan (2026-12-06)

Akun Google milik user, aplikasi OAuth berstatus Testing (Publish butuh data branding), akses `drive.file` (package
hanya bisa melihat file buatannya sendiri). Semua di folder `manggdb-uji-real/`.

- `gdrive-auth` (kode ditukar dari alamat redirect), `check`: Drive bisa ditulis.
- Backup ke local + s3 + Drive: SHA-256 di ketiganya sama dengan log.
- `list`, `restore --disk=manggdb-gdrive`: isi sama persis dengan database asli. `verify` LULUS.
- File 25 MB (20 MB data acak): upload resumable 4 potongan, checksum sama, restore mengembalikan data acak utuh.
- Aturan simpan: 3 asli + 40 palsu, harapan 28 disimpan 15 dihapus; hasil sama, file lain utuh, local/s3 0 dihapus.
- Panel lewat HTTP: unduh 25 MB dari Drive, checksum sama, tercatat.
- Token dicabut (token palsu di proses uji, token asli tidak diubah): status Sebagian, lalu disusulkan dengan token asli.

Temuan saat uji, langsung diperbaiki:

| ID | Tingkat | Temuan | Perbaikan |
|---|---|---|---|
| TS3 | Sedang | Upload multipart S3 yang gagal (koneksi timeout ke penyedia S3) meninggalkan 3 potongan 10,1 MB yang tidak terlihat sebagai file tetapi tetap ditagih. Terulang setiap kali gagal. | Upload multipart yang gagal dibatalkan (`abortMultipartUpload`). Dibuktikan di S3 sungguhan: upload dipaksa gagal, 0 potongan tertinggal. |
| TS4 | Rendah | Pesan gagal multipart berisi error yang sama untuk setiap bagian beserta URL, sangat panjang di riwayat dan email. | Diringkas jadi satu baris (`Upload multipart gagal: cURL error 56: ...`), pesan lain dibatasi 600 karakter. `PesanGagalUploadTest`. |
| TS5 | Rendah | Google menjawab token dicabut dengan `invalid_grant` / "Bad Request", jadi pesan hanya "Bad Request". Test lama memakai respons tiruan yang berbeda dari aslinya. | Pesan menjelaskan akses dicabut/kedaluwarsa (dan batas 7 hari status Testing), Client ID/secret salah. Test memakai bentuk respons asli. |
| DOC1 | Rendah | Tutorial menyuruh Publish app tanpa menyebut syarat branding, status Testing, Test users, dan secret yang hanya tampil sekali. | Tutorial bagian 7 diperbarui dengan link langsung ke halaman Google Cloud. |

Regresi: Mac PHP 8.4 dan 8.5 143 lulus (2 dilewati, khusus MariaDB).

## Putaran 4: upgrade, PostgreSQL sungguhan, database besar (2026-12-06)

| Uji | Hasil |
|---|---|
| Upgrade v0.3.0 ke v0.3.1 di aplikasi berisi riwayat | Migrasi jalan, backup lama yang tersimpan sebagian (dulu tercatat gagal) jadi Sebagian, panel/pengaturan/keamanan terbuka tanpa error, backup buatan v0.3.0 direstore oleh v0.3.1 |
| PostgreSQL ke local + S3 + Google Drive | Checksum sama di ketiganya; restore dari Drive dan S3: jumlah baris, function, view, enum, isi, bytea 12,8 MB, posisi sequence sama; verify LULUS |
| 1 juta baris (dump SQL ~1,1 GB), `mysqldump` | Backup 8,5 dtk (file 97 MB), restore 34 dtk, isi sama, `memory_limit` 128M |
| 1 juta baris, dump PHP | Backup 10,6 dtk, restore 38 dtk, isi sama, `memory_limit` 128M |

Temuan:

| ID | Tingkat | Temuan | Perbaikan |
|---|---|---|---|
| JD4 | Rendah | Setelah upgrade, backup lama yang tujuan gagalnya sudah dicabut dari pengaturan diubah jadi berhasil dengan pesan "sudah disusulkan", padahal tidak ada yang disalin. | Pesan "tujuan yang sempat gagal sudah tidak dipakai lagi". `Putaran4AuditTest`. |

Regresi: Mac PHP 8.4 dan 8.5 144 lulus (2 dilewati, khusus MariaDB).
