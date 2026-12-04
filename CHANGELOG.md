# Changelog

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
