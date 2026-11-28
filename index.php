<?php
declare(strict_types=1);
require_once __DIR__ . '/core/bootstrap.php';
$csrf = safevault_csrf_token();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#2563eb">
    <title>SafeVault AutoBackup</title>
    <link rel="icon" type="image/png" href="assets/brand/safevault-logo.png">
    <link rel="apple-touch-icon" href="assets/brand/safevault-logo.png">
    <link rel="stylesheet" href="assets/app.css">
</head>
<body data-csrf="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">

<header class="topbar">
    <div class="topbar-inner">
        <div class="brand">
            <img
                class="brand-icon"
                src="assets/brand/safevault-logo.png"
                width="44"
                height="44"
                alt=""
                aria-hidden="true"
            >
            <div>
                <div>SafeVault AutoBackup</div>
                <div class="brand-sub">Backup &amp; Pulihkan Website Otomatis ke Cloud</div>
            </div>
        </div>
        <div id="topActions" class="btn-group hidden">
            <span id="siteBadge" class="badge badge-blue">Website</span>
            <button type="button" id="btnLogout" class="btn btn-outline btn-sm">Keluar</button>
        </div>
    </div>
</header>

<section id="viewSetup" class="auth-wrap hidden">
    <div class="card">
        <div class="card-title">Selamat Datang di SafeVault</div>
        <p class="card-desc">Langkah pertama: buat akun admin untuk melindungi panel backup website Anda. Tidak perlu pengetahuan coding.</p>
        <form id="formSetup">
            <div class="field">
                <label for="setupSiteName">Nama Website Anda</label>
                <input type="text" id="setupSiteName" placeholder="Contoh: Toko Online Saya" required>
            </div>
            <div class="field">
                <label for="setupUser">Nama Pengguna Admin</label>
                <input type="text" id="setupUser" placeholder="Minimal 3 huruf (contoh: admin)" required minlength="3">
            </div>
            <div class="field">
                <label for="setupPass">Kata Sandi Admin</label>
                <input type="password" id="setupPass" placeholder="Minimal 8 karakter" required minlength="8">
            </div>
            <button type="submit" class="btn btn-primary" style="width:100%;">Buat Akun &amp; Mulai Pengaturan</button>
        </form>
    </div>
</section>

<section id="viewLogin" class="auth-wrap hidden">
    <div class="card">
        <div class="card-title">Masuk ke Panel SafeVault</div>
        <p class="card-desc">Masukkan akun admin Anda untuk mengelola cadangan dan pemulihan website.</p>
        <form id="formLogin">
            <div class="field">
                <label for="loginUser">Nama Pengguna</label>
                <input type="text" id="loginUser" required>
            </div>
            <div class="field">
                <label for="loginPass">Kata Sandi</label>
                <input type="password" id="loginPass" required>
            </div>
            <button type="submit" class="btn btn-primary" style="width:100%;">Masuk</button>
        </form>
    </div>
</section>

<main id="viewApp" class="container hidden">
    <nav class="tabs">
        <button type="button" class="tab-btn active" data-tab="overview">1. Beranda &amp; Cadangkan</button>
        <button type="button" class="tab-btn" data-tab="restore">2. Riwayat &amp; Pulihkan</button>
        <button type="button" class="tab-btn" data-tab="clouds">3. Tujuan Cloud</button>
        <button type="button" class="tab-btn" data-tab="website">4. Website &amp; Database</button>
        <button type="button" class="tab-btn" data-tab="schedule">5. Jadwal &amp; Notifikasi</button>
    </nav>

    <div id="tab-overview" class="tab-panel">
        <div class="grid-3">
            <div class="stat-box">
                <div class="stat-label">Status Backup Terakhir</div>
                <div id="statLastStatus" class="stat-value">Belum Ada</div>
                <div id="statLastTime" class="hint">Belum pernah dicadangkan</div>
            </div>
            <div class="stat-box">
                <div class="stat-label">Tujuan Cloud Aktif</div>
                <div id="statClouds" class="stat-value">0 Cloud</div>
                <div id="statCloudNames" class="hint">Aktifkan di menu Tujuan Cloud</div>
            </div>
            <div class="stat-box">
                <div class="stat-label">Jadwal Otomatis</div>
                <div id="statSchedule" class="stat-value">Harian</div>
                <div id="statRetention" class="hint">Simpan 7 cadangan terakhir</div>
            </div>
        </div>

        <div class="card">
            <div class="card-title">Cadangkan Website Sekarang (1-Klik)</div>
            <p class="card-desc">Mengemas seluruh file source code, konten upload, dan database website Anda lalu mengirimkannya langsung ke Google Drive, Cloudflare R2, dan MEGA yang aktif.</p>
            <div class="btn-group">
                <button type="button" id="btnRunBackup" class="btn btn-success">Cadangkan Sekarang</button>
                <button type="button" id="btnRefreshOverview" class="btn btn-outline">Muat Ulang Status</button>
            </div>
            <div id="backupResultBox" class="alert-box hidden" style="margin-top:14px;"></div>
        </div>

        <div class="card">
            <div class="card-title">Catatan Aktivitas Terbaru</div>
            <div id="logList"><p class="hint">Memuat aktivitas...</p></div>
        </div>
    </div>

    <div id="tab-restore" class="tab-panel hidden">
        <div class="card">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
                <div>
                    <div class="card-title">Daftar Cadangan di Cloud &amp; Pemulihan 1-Klik</div>
                    <p class="card-desc" style="margin-bottom:0;">Jika website mengalami error, terhapus, atau terkena malware, pilih cadangan di bawah untuk memulihkannya dengan aman.</p>
                </div>
                <button type="button" id="btnReloadBackups" class="btn btn-outline btn-sm">Segarkan Daftar</button>
            </div>
            <div id="backupListErrors" class="alert-box hidden"></div>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Nama File Cadangan</th>
                            <th>Lokasi Cloud</th>
                            <th>Ukuran</th>
                            <th>Tanggal</th>
                            <th>Keamanan</th>
                            <th>Tindakan</th>
                        </tr>
                    </thead>
                    <tbody id="backupTableBody">
                        <tr><td colspan="6" class="hint">Klik Segarkan Daftar untuk memuat cadangan dari cloud.</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div id="tab-clouds" class="tab-panel hidden">
        <div class="card">
            <div class="card-title">Google Drive</div>
            <p class="card-desc">Cocok untuk pemilik website yang sudah punya akun Google. File backup akan disimpan rapi di satu folder khusus Google Drive Anda.</p>
            <label class="checkbox-row"><input type="checkbox" id="gdEnabled"> Aktifkan Backup ke Google Drive</label>
            <div class="grid-2">
                <div class="field">
                    <label for="gdClientId">Google OAuth Client ID</label>
                    <input type="text" id="gdClientId" placeholder="xxxx.apps.googleusercontent.com">
                </div>
                <div class="field">
                    <label for="gdClientSecret">Google OAuth Client Secret</label>
                    <input type="password" id="gdClientSecret" placeholder="Kosongkan jika tidak ingin mengubah">
                </div>
            </div>
            <div class="field">
                <label for="gdFolder">Nama Folder di Google Drive</label>
                <input type="text" id="gdFolder" placeholder="SafeVault Backups">
                <div class="hint">Redirect URI untuk Google Cloud Console: <code id="oauthRedirectText"></code></div>
            </div>
            <div class="btn-group">
                <button type="button" id="btnConnectGDrive" class="btn btn-primary btn-sm">Hubungkan Akun Google Drive</button>
                <button type="button" class="btn btn-outline btn-sm btn-test-cloud" data-provider="gdrive">Uji Koneksi Google Drive</button>
                <span id="gdStatusBadge" class="badge badge-gray">Belum Terhubung</span>
            </div>
        </div>

        <div class="card">
            <div class="card-title">Cloudflare R2 (S3-Compatible)</div>
            <p class="card-desc">Penyimpanan cloud super cepat dengan gratis 10 GB pertama dan bebas biaya unduh (zero egress) saat Anda melakukan restore.</p>
            <label class="checkbox-row"><input type="checkbox" id="r2Enabled"> Aktifkan Backup ke Cloudflare R2</label>
            <div class="grid-2">
                <div class="field">
                    <label for="r2AccountId">Cloudflare Account ID</label>
                    <input type="text" id="r2AccountId" placeholder="32 karakter hex dari dashboard Cloudflare">
                </div>
                <div class="field">
                    <label for="r2Bucket">Nama Bucket R2</label>
                    <input type="text" id="r2Bucket" placeholder="contoh: backup-website-saya">
                </div>
                <div class="field">
                    <label for="r2AccessKey">Access Key ID</label>
                    <input type="text" id="r2AccessKey">
                </div>
                <div class="field">
                    <label for="r2SecretKey">Secret Access Key</label>
                    <input type="password" id="r2SecretKey" placeholder="Kosongkan jika tidak ingin mengubah">
                </div>
            </div>
            <div class="field">
                <label for="r2Prefix">Folder / Prefix di dalam Bucket</label>
                <input type="text" id="r2Prefix" placeholder="safevault/">
            </div>
            <div class="btn-group">
                <button type="button" class="btn btn-outline btn-sm btn-test-cloud" data-provider="r2">Uji Koneksi Cloudflare R2</button>
            </div>
        </div>

        <div class="card">
            <div class="card-title">MEGA (MegaDrive)</div>
            <p class="card-desc">Mendukung MEGA S4 (berjalan langsung di Shared Hosting &amp; VPS) serta MEGA Cloud Drive via rclone (khusus VPS).</p>
            <label class="checkbox-row"><input type="checkbox" id="megaEnabled"> Aktifkan Backup ke MEGA</label>
            <div class="field">
                <label for="megaMode">Mode Koneksi MEGA</label>
                <select id="megaMode">
                    <option value="s4">MEGA S4 Object Storage (Direkomendasikan: Jalan di Hosting &amp; VPS)</option>
                    <option value="rclone">MEGA Cloud Drive via rclone (Khusus Server VPS)</option>
                </select>
            </div>
            <div id="megaS4Fields">
                <div class="grid-2">
                    <div class="field">
                        <label for="megaEndpoint">Endpoint MEGA S4</label>
                        <input type="text" id="megaEndpoint" placeholder="https://s3.eu-central-1.s4.mega.io">
                    </div>
                    <div class="field">
                        <label for="megaRegion">Region MEGA S4</label>
                        <input type="text" id="megaRegion" placeholder="eu-central-1">
                    </div>
                    <div class="field">
                        <label for="megaAccessKey">Access Key ID</label>
                        <input type="text" id="megaAccessKey">
                    </div>
                    <div class="field">
                        <label for="megaSecretKey">Secret Access Key</label>
                        <input type="password" id="megaSecretKey" placeholder="Kosongkan jika tidak ingin mengubah">
                    </div>
                    <div class="field">
                        <label for="megaBucket">Nama Bucket MEGA</label>
                        <input type="text" id="megaBucket" placeholder="backup-website">
                    </div>
                    <div class="field">
                        <label for="megaPrefix">Prefix Folder</label>
                        <input type="text" id="megaPrefix" placeholder="safevault/">
                    </div>
                </div>
            </div>
            <div id="megaRcloneFields" class="hidden">
                <div class="field">
                    <label for="megaRcloneRemote">Nama Remote rclone di VPS</label>
                    <input type="text" id="megaRcloneRemote" placeholder="mega:SafeVaultBackups">
                    <div class="hint">Pastikan Anda sudah menjalankan <code>rclone config</code> di VPS untuk remote bernama <code>mega</code>.</div>
                </div>
            </div>
            <div class="btn-group">
                <button type="button" class="btn btn-outline btn-sm btn-test-cloud" data-provider="mega">Uji Koneksi MEGA</button>
            </div>
        </div>

        <button type="button" class="btn btn-primary btn-save-all">Simpan Pengaturan Cloud</button>
    </div>

    <div id="tab-website" class="tab-panel hidden">
        <div class="card">
            <div class="card-title">Folder Website &amp; Jenis Aplikasi</div>
            <p class="card-desc">Tentukan folder utama website yang akan diamankan. Klik Deteksi Otomatis jika Anda menggunakan WordPress atau Laravel.</p>
            <div class="grid-2">
                <div class="field">
                    <label for="siteNameInput">Nama Website</label>
                    <input type="text" id="siteNameInput">
                </div>
                <div class="field">
                    <label for="targetPreset">Jenis Website</label>
                    <select id="targetPreset">
                        <option value="wordpress">WordPress</option>
                        <option value="laravel">Laravel</option>
                        <option value="codeigniter">CodeIgniter / PHP Native</option>
                        <option value="custom">Custom / Website Statis</option>
                    </select>
                </div>
            </div>
            <div class="field">
                <label for="targetRoot">Lokasi Folder Utama Website (Document Root)</label>
                <input type="text" id="targetRoot">
                <div class="hint">Biasanya otomatis menunjuk ke folder induk tempat SafeVault dipasang (misalnya <code>public_html</code> atau <code>/var/www/html</code>).</div>
            </div>
            <div class="btn-group" style="margin-bottom:14px;">
                <button type="button" id="btnAutoDetect" class="btn btn-outline btn-sm">Deteksi Otomatis Database (WordPress / Laravel)</button>
            </div>
            <label class="checkbox-row"><input type="checkbox" id="includeFiles"> Cadangkan File Website (Source Code, Tema, Plugin, Gambar/Konten)</label>
            <label class="checkbox-row"><input type="checkbox" id="includeDb"> Cadangkan Database Website</label>
            <div class="field">
                <label for="excludePatterns">Folder atau Pola yang Dikecualikan (satu per baris)</label>
                <textarea id="excludePatterns" rows="4"></textarea>
            </div>
        </div>

        <div class="card">
            <div class="card-title">Koneksi Database Website</div>
            <p class="card-desc">Aman untuk Shared Hosting maupun VPS karena menggunakan mesin Pure-PHP PDO tanpa bergantung pada izin shell.</p>
            <div class="grid-2">
                <div class="field">
                    <label for="dbDriver">Jenis Database</label>
                    <select id="dbDriver">
                        <option value="mysql">MySQL / MariaDB</option>
                        <option value="pgsql">PostgreSQL</option>
                    </select>
                </div>
                <div class="field">
                    <label for="dbHost">Host Database</label>
                    <input type="text" id="dbHost" placeholder="127.0.0.1 atau localhost">
                </div>
                <div class="field">
                    <label for="dbPort">Port</label>
                    <input type="number" id="dbPort" value="3306">
                </div>
                <div class="field">
                    <label for="dbName">Nama Database</label>
                    <input type="text" id="dbName">
                </div>
                <div class="field">
                    <label for="dbUser">Username Database</label>
                    <input type="text" id="dbUser">
                </div>
                <div class="field">
                    <label for="dbPass">Password Database</label>
                    <input type="password" id="dbPass" placeholder="Kosongkan jika tidak ingin mengubah">
                </div>
            </div>
            <div class="btn-group">
                <button type="button" id="btnTestDb" class="btn btn-outline btn-sm">Uji Koneksi Database</button>
            </div>
        </div>

        <div class="card">
            <div class="card-title">Enkripsi Arsip Backup (Opsional)</div>
            <p class="card-desc">Jika diaktifkan, arsip backup akan dikunci dengan enkripsi AES-256-GCM sebelum dikirim ke cloud. Simpan kata sandi ini di tempat aman.</p>
            <label class="checkbox-row"><input type="checkbox" id="encEnabled"> Aktifkan Enkripsi File Backup (AES-256-GCM)</label>
            <div class="field">
                <label for="encPass">Kata Sandi Enkripsi Arsip</label>
                <input type="password" id="encPass" placeholder="Minimal 8 karakter (kosongkan jika tidak diubah)">
            </div>
        </div>

        <button type="button" class="btn btn-primary btn-save-all">Simpan Pengaturan Website &amp; Database</button>
    </div>

    <div id="tab-schedule" class="tab-panel hidden">
        <div class="card">
            <div class="card-title">Jadwal Backup Otomatis &amp; Retensi</div>
            <p class="card-desc">Atur seberapa sering website dicadangkan otomatis dan berapa banyak cadangan lama yang disimpan agar cloud tidak penuh.</p>
            <label class="checkbox-row"><input type="checkbox" id="schedEnabled"> Aktifkan Jadwal Backup Otomatis</label>
            <div class="grid-2">
                <div class="field">
                    <label for="schedFreq">Frekuensi Backup</label>
                    <select id="schedFreq">
                        <option value="daily">Setiap Hari (Direkomendasikan)</option>
                        <option value="12hours">Setiap 12 Jam</option>
                        <option value="6hours">Setiap 6 Jam</option>
                        <option value="weekly">Setiap Minggu</option>
                        <option value="monthly">Setiap Bulan</option>
                    </select>
                </div>
                <div class="field">
                    <label for="schedRetention">Jumlah Cadangan yang Disimpan (Retensi)</label>
                    <input type="number" id="schedRetention" min="1" max="90" value="7">
                    <div class="hint">Cadangan yang lebih lama dari batas ini akan dihapus otomatis dari cloud.</div>
                </div>
            </div>

            <div class="field">
                <label>Cara 1 (Shared Hosting / Non-IT): Link Web-Cron Otomatis</label>
                <div class="copy-box">
                    <code id="cronUrlText"></code>
                    <button type="button" class="btn btn-outline btn-sm btn-copy" data-target="cronUrlText">Salin</button>
                </div>
                <div class="hint">Tempel link ini ke layanan gratis <strong>cron-job.org</strong> atau menu <strong>Cron Jobs</strong> di cPanel/hPanel Anda.</div>
            </div>

            <div class="field">
                <label>Cara 2 (Server VPS): Perintah Crontab Linux</label>
                <div class="copy-box">
                    <code id="cliCronText"></code>
                    <button type="button" class="btn btn-outline btn-sm btn-copy" data-target="cliCronText">Salin</button>
                </div>
                <div class="hint">Atau jalankan <code>bash install-vps.sh</code> di folder SafeVault pada VPS Anda.</div>
            </div>
        </div>

        <div class="card">
            <div class="card-title">Notifikasi Laporan Backup</div>
            <p class="card-desc">Dapatkan kabar langsung setiap kali backup otomatis selesai atau jika ada gangguan.</p>
            <label class="checkbox-row"><input type="checkbox" id="notifEmailEnabled"> Kirim Laporan ke Email</label>
            <div class="field">
                <label for="notifEmailTo">Alamat Email Tujuan</label>
                <input type="email" id="notifEmailTo" placeholder="owner@domainanda.com">
            </div>

            <label class="checkbox-row"><input type="checkbox" id="notifTgEnabled"> Kirim Laporan ke Telegram Bot</label>
            <div class="grid-2">
                <div class="field">
                    <label for="notifTgToken">Telegram Bot Token</label>
                    <input type="password" id="notifTgToken" placeholder="Kosongkan jika tidak ingin mengubah">
                </div>
                <div class="field">
                    <label for="notifTgChatId">Telegram Chat ID</label>
                    <input type="text" id="notifTgChatId" placeholder="Contoh: 123456789">
                </div>
            </div>

            <label class="checkbox-row"><input type="checkbox" id="notifWebhookEnabled"> Kirim ke Webhook (Discord / Slack / Lainnya)</label>
            <div class="field">
                <label for="notifWebhookUrl">URL Webhook</label>
                <input type="url" id="notifWebhookUrl" placeholder="https://...">
            </div>
        </div>

        <button type="button" class="btn btn-primary btn-save-all">Simpan Jadwal &amp; Notifikasi</button>
    </div>
</main>

<div id="restoreModal" class="modal-backdrop hidden">
    <div class="modal-card">
        <div class="card-title">Konfirmasi Pemulihan Website</div>
        <p class="card-desc">Anda akan memulihkan website dari arsip: <strong id="modalBackupName"></strong></p>
        <div class="alert-box">
            Sistem akan membuat salinan pengaman database lokal secara otomatis sebelum menimpa data saat ini. Pastikan Anda memilih komponen yang tepat.
        </div>
        <label class="checkbox-row"><input type="checkbox" id="modalRestoreFiles" checked> Pulihkan File Website (Source Code &amp; Konten)</label>
        <label class="checkbox-row"><input type="checkbox" id="modalRestoreDb" checked> Pulihkan Database Website</label>
        <div id="modalEncWrap" class="field hidden">
            <label for="modalPassphrase">Kata Sandi Enkripsi Arsip</label>
            <input type="password" id="modalPassphrase" placeholder="Kosongkan jika sama dengan pengaturan tersimpan">
        </div>
        <div class="btn-group" style="margin-top:16px;justify-content:flex-end;">
            <button type="button" id="btnCancelRestore" class="btn btn-outline">Batal</button>
            <button type="button" id="btnConfirmRestore" class="btn btn-danger">Mulai Pulihkan Sekarang</button>
        </div>
    </div>
</div>

<div id="toast" class="hidden"></div>

<script src="assets/app.js"></script>
</body>
</html>
