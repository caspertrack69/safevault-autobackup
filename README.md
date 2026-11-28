# SafeVault AutoBackup v1.0

Tools backup dan pemulihan (restore) website otomatis yang dirancang khusus agar mudah digunakan oleh pemilik website non-IT. Berjalan mulus di **Shared Hosting** (cPanel, hPanel, DirectAdmin, Plesk) maupun **VPS Linux** tanpa perlu Composer, Node.js, atau Docker.

## Fitur Utama

1. **Multi-Cloud Storage**: Kirim cadangan otomatis ke satu atau sekaligus tiga tujuan:
   - **Google Drive** (OAuth2 1-klik hubungkan akun)
   - **Cloudflare R2** (S3-Compatible Pure-PHP, bebas biaya egress saat restore)
   - **MEGA (MegaDrive)** (Mendukung MEGA S4 untuk Shared Hosting & VPS, serta mode rclone untuk MEGA Cloud Drive di VPS)
2. **Backup Lengkap (Source Code, Konten & Database)**:
   - Mesin **Pure-PHP PDO** untuk MySQL/MariaDB dan PostgreSQL (tetap berjalan di Shared Hosting meskipun fungsi `mysqldump` atau `exec` diblokir).
   - Tombol **Deteksi Otomatis** untuk membaca konfigurasi database dari WordPress (`wp-config.php`) atau Laravel (`.env`).
3. **Pemulihan 1-Klik yang Aman (Safe Restore)**:
   - Pilih cadangan dari daftar cloud, lalu klik **Pulihkan**.
   - Otomatis membuat snapshot pengaman database lokal sebelum menimpa data saat ini.
4. **Enkripsi AES-256-GCM & Retensi Otomatis**:
   - Arsip dapat dikunci dengan kata sandi enkripsi sebelum meninggalkan server.
   - Cadangan lama terhapus otomatis sesuai batas retensi (misal simpan 7 cadangan terakhir).
5. **Notifikasi Status**: Laporan otomatis ke Telegram Bot, Email, atau Webhook (Discord/Slack).

## Persyaratan Server

- PHP **8.0 atau lebih baru**
- Ekstensi PHP standar (sudah aktif di hampir semua hosting): `curl`, `zip`, `openssl`, `pdo_mysql` (atau `pdo_pgsql`)

## Cara Pemasangan (5 Menit, Tanpa Coding)

### A. Untuk Shared Hosting (cPanel / hPanel / DirectAdmin)
1. Ekstrak file `safevault-autobackup.zip`, lalu unggah folder `safevault-autobackup` ke dalam folder `public_html` Anda (bisa diganti nama menjadi `safevault` agar lebih singkat).
2. Buka alamat `https://domainanda.com/safevault` melalui browser.
3. Buat akun admin pada layar pertama.
4. Masuk ke menu **4. Website & Database**, klik tombol **Deteksi Otomatis** (untuk WordPress/Laravel) atau isi data database secara manual, lalu klik **Uji Koneksi Database** dan simpan.
5. Masuk ke menu **3. Tujuan Cloud**, aktifkan Google Drive, Cloudflare R2, atau MEGA, lalu klik **Uji Koneksi**.
6. Masuk ke menu **5. Jadwal & Notifikasi**, salin **Link Web-Cron Otomatis**, lalu tempelkan ke menu **Cron Jobs** di cPanel atau layanan gratis **cron-job.org** (atur jalan setiap jam atau setiap hari).

### B. Untuk Server VPS (Ubuntu / Debian / AlmaLinux)
1. Letakkan folder `safevault-autobackup` di dalam direktori web server Anda (misal `/var/www/html/safevault`).
2. Jika menggunakan **Nginx**, salin aturan keamanan dari file `nginx.conf.example` ke konfigurasi blok `server {}` Anda lalu muat ulang Nginx.
3. Jalankan skrip pemasangan otomatis untuk mengatur izin folder dan jadwal cron harian:
   ```bash
   cd /var/www/html/safevault
   bash install-vps.sh
   ```
4. Buka `https://domainanda.com/safevault` melalui browser dan selesaikan pengaturan.

## Panduan Menghubungkan 3 Tujuan Cloud

### 1. Google Drive
1. Buka Google Cloud Console, buat project baru, lalu aktifkan **Google Drive API**.
2. Masuk ke **APIs & Services > Credentials > Create Credentials > OAuth client ID** (pilih **Web application**).
3. Pada bagian **Authorized redirect URIs**, tempelkan alamat `Redirect URI` yang tampil di panel SafeVault menu **Tujuan Cloud**.
4. Salin **Client ID** dan **Client Secret** ke panel SafeVault, klik **Simpan**, lalu klik **Hubungkan Akun Google Drive**.

### 2. Cloudflare R2
1. Masuk ke Dashboard Cloudflare, buka menu **R2 Object Storage**, lalu buat **Bucket** baru (misal `backup-website-saya`).
2. Klik **Manage R2 API Tokens > Create API Token** dengan izin **Object Read & Write**.
3. Salin **Account ID**, **Access Key ID**, **Secret Access Key**, dan **Nama Bucket** ke panel SafeVault, lalu klik **Uji Koneksi Cloudflare R2**.

### 3. MEGA (MegaDrive)
- **Cara Termudah (Shared Hosting & VPS) via MEGA S4**:
  1. Aktifkan layanan **MEGA S4 Object Storage** di akun MEGA Anda dan buat satu Bucket.
  2. Buat **Access Key** dan **Secret Key**, lalu salin Endpoint Region (contoh `https://s3.eu-central-1.s4.mega.io`), Access Key, Secret Key, dan Nama Bucket ke panel SafeVault.
- **Cara Alternatif (Khusus VPS) via MEGA Cloud Drive + rclone**:
  1. Pasang `rclone` di VPS lalu jalankan `rclone config` untuk menambahkan akun MEGA dengan nama remote `mega`.
  2. Di panel SafeVault, ubah **Mode Koneksi MEGA** menjadi `rclone`, lalu isi `mega:SafeVaultBackups`.

## Keamanan Penting
- Folder `storage/` dan `core/` sudah dilindungi oleh `.htaccess` (Apache) dan `nginx.conf.example` (Nginx).
- Seluruh kata sandi database, secret key cloud, dan refresh token Google Drive disimpan dalam bentuk terenkripsi AES-256-GCM di `storage/config/settings.enc.json`.
- Simpan kata sandi enkripsi arsip Anda di pengelola kata sandi (password manager) jika Anda mengaktifkan fitur Enkripsi Arsip.
