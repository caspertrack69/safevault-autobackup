<?php
declare(strict_types=1);

require_once __DIR__ . '/core/bootstrap.php';

use SafeVault\Auth;
use SafeVault\BackupManager;
use SafeVault\Config;
use SafeVault\DatabaseEngine;
use SafeVault\Logger;
use SafeVault\Storage\GoogleDriveStorage;

$action = (string)($_GET['action'] ?? '');
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

// Baca body JSON jika POST
$input = [];
if ($method === 'POST') {
    $rawBody = file_get_contents('php://input');
    if (is_string($rawBody) && trim($rawBody) !== '') {
        $decoded = json_decode($rawBody, true);
        if (is_array($decoded)) {
            $input = $decoded;
        }
    }
    // Validasi CSRF untuk semua permintaan POST
    $csrfHeader = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($input['csrf_token'] ?? null);
    if (!safevault_verify_csrf(is_string($csrfHeader) ? $csrfHeader : null)) {
        safevault_json(['ok' => false, 'error' => 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.'], 403);
    }
}

$config = Config::load();
date_default_timezone_set((string)($config['timezone'] ?? 'Asia/Jakarta'));

// Endpoint publik (sebelum login)
if ($action === 'status') {
    safevault_json([
        'ok' => true,
        'installed' => !empty($config['installed']),
        'authenticated' => Auth::isLoggedIn(),
        'csrf_token' => safevault_csrf_token(),
        'version' => SAFEVAULT_VERSION,
        'base_url' => safevault_base_url(),
        'php_version' => PHP_VERSION,
        'extensions' => [
            'curl' => function_exists('curl_init'),
            'zip' => class_exists('ZipArchive'),
            'openssl' => function_exists('openssl_encrypt'),
            'pdo_mysql' => extension_loaded('pdo_mysql'),
            'pdo_pgsql' => extension_loaded('pdo_pgsql'),
        ],
    ]);
}

if ($action === 'setup_admin' && $method === 'POST') {
    if (!empty($config['installed'])) {
        safevault_json(['ok' => false, 'error' => 'Akun admin sudah dibuat sebelumnya.'], 400);
    }
    $username = trim((string)($input['username'] ?? ''));
    $password = (string)($input['password'] ?? '');
    $siteName = trim((string)($input['site_name'] ?? 'Website Saya'));

    if (strlen($username) < 3 || strlen($password) < 8) {
        safevault_json(['ok' => false, 'error' => 'Nama pengguna minimal 3 karakter dan kata sandi minimal 8 karakter.'], 422);
    }

    $config['installed'] = true;
    $config['site_name'] = $siteName !== '' ? $siteName : 'Website Saya';
    $config['admin'] = [
        'username' => $username,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
    ];
    Config::save($config);

    session_regenerate_id(true);
    $_SESSION['safevault_auth'] = true;
    $_SESSION['safevault_user'] = $username;
    Logger::success('Instalasi awal SafeVault selesai.', ['admin' => $username]);
    safevault_json(['ok' => true, 'message' => 'Akun admin berhasil dibuat.']);
}

if ($action === 'login' && $method === 'POST') {
    $username = trim((string)($input['username'] ?? ''));
    $password = (string)($input['password'] ?? '');
    $result = Auth::login($username, $password);
    safevault_json($result, $result['ok'] ? 200 : 401);
}

if ($action === 'logout' && $method === 'POST') {
    Auth::logout();
    safevault_json(['ok' => true]);
}

// Semua endpoint berikut wajib login
Auth::requireLogin();

try {
    switch ($action) {
        case 'get_config':
            safevault_json([
                'ok' => true,
                'config' => Config::sanitizeForUi($config),
                'cron_url' => safevault_base_url() . '/cron.php?token=' . urlencode((string)$config['cron_token']),
                'cli_cron' => '0 2 * * * php ' . SAFEVAULT_ROOT . '/cron.php >/dev/null 2>&1',
                'oauth_redirect' => safevault_base_url() . '/oauth-callback.php',
            ]);

        case 'save_config':
            if ($method !== 'POST') {
                safevault_json(['ok' => false, 'error' => 'Metode harus POST.'], 405);
            }
            $new = $config;

            if (isset($input['site_name'])) {
                $new['site_name'] = trim((string)$input['site_name']) ?: 'Website Saya';
            }
            if (isset($input['timezone'])) {
                $new['timezone'] = trim((string)$input['timezone']) ?: 'Asia/Jakarta';
            }
            if (isset($input['target']) && is_array($input['target'])) {
                $t = $input['target'];
                $new['target']['preset'] = (string)($t['preset'] ?? $new['target']['preset']);
                $new['target']['root_path'] = trim((string)($t['root_path'] ?? $new['target']['root_path']));
                $new['target']['include_files'] = !empty($t['include_files']);
                $new['target']['include_database'] = !empty($t['include_database']);
                if (isset($t['exclude_patterns']) && is_array($t['exclude_patterns'])) {
                    $new['target']['exclude_patterns'] = array_values(array_filter(array_map('trim', $t['exclude_patterns'])));
                }
            }
            if (isset($input['database']) && is_array($input['database'])) {
                $d = $input['database'];
                $new['database']['driver'] = (string)($d['driver'] ?? 'mysql');
                $new['database']['host'] = trim((string)($d['host'] ?? '127.0.0.1'));
                $new['database']['port'] = (int)($d['port'] ?? 3306);
                $new['database']['name'] = trim((string)($d['name'] ?? ''));
                $new['database']['user'] = trim((string)($d['user'] ?? ''));
                if (isset($d['password']) && (string)$d['password'] !== '') {
                    $new['database']['password'] = (string)$d['password'];
                }
            }
            if (isset($input['schedule']) && is_array($input['schedule'])) {
                $s = $input['schedule'];
                $new['schedule']['enabled'] = !empty($s['enabled']);
                $new['schedule']['frequency'] = (string)($s['frequency'] ?? 'daily');
                $new['schedule']['retention_count'] = max(1, min(90, (int)($s['retention_count'] ?? 7)));
            }
            if (isset($input['encryption']) && is_array($input['encryption'])) {
                $e = $input['encryption'];
                $new['encryption']['enabled'] = !empty($e['enabled']);
                if (isset($e['passphrase']) && (string)$e['passphrase'] !== '') {
                    $new['encryption']['passphrase'] = (string)$e['passphrase'];
                }
            }
            if (isset($input['destinations']) && is_array($input['destinations'])) {
                $dst = $input['destinations'];
                if (isset($dst['gdrive']) && is_array($dst['gdrive'])) {
                    $g = $dst['gdrive'];
                    $new['destinations']['gdrive']['enabled'] = !empty($g['enabled']);
                    $new['destinations']['gdrive']['client_id'] = trim((string)($g['client_id'] ?? ''));
                    if (isset($g['client_secret']) && (string)$g['client_secret'] !== '') {
                        $new['destinations']['gdrive']['client_secret'] = trim((string)$g['client_secret']);
                    }
                    $new['destinations']['gdrive']['folder_name'] = trim((string)($g['folder_name'] ?? 'SafeVault Backups')) ?: 'SafeVault Backups';
                }
                if (isset($dst['r2']) && is_array($dst['r2'])) {
                    $r = $dst['r2'];
                    $new['destinations']['r2']['enabled'] = !empty($r['enabled']);
                    $new['destinations']['r2']['account_id'] = trim((string)($r['account_id'] ?? ''));
                    $new['destinations']['r2']['access_key_id'] = trim((string)($r['access_key_id'] ?? ''));
                    if (isset($r['secret_access_key']) && (string)$r['secret_access_key'] !== '') {
                        $new['destinations']['r2']['secret_access_key'] = trim((string)$r['secret_access_key']);
                    }
                    $new['destinations']['r2']['bucket'] = trim((string)($r['bucket'] ?? ''));
                    $new['destinations']['r2']['prefix'] = trim((string)($r['prefix'] ?? 'safevault/'));
                }
                if (isset($dst['mega']) && is_array($dst['mega'])) {
                    $m = $dst['mega'];
                    $new['destinations']['mega']['enabled'] = !empty($m['enabled']);
                    $new['destinations']['mega']['mode'] = (string)($m['mode'] ?? 's4');
                    $new['destinations']['mega']['endpoint'] = trim((string)($m['endpoint'] ?? 'https://s3.eu-central-1.s4.mega.io'));
                    $new['destinations']['mega']['region'] = trim((string)($m['region'] ?? 'eu-central-1'));
                    $new['destinations']['mega']['access_key_id'] = trim((string)($m['access_key_id'] ?? ''));
                    if (isset($m['secret_access_key']) && (string)$m['secret_access_key'] !== '') {
                        $new['destinations']['mega']['secret_access_key'] = trim((string)$m['secret_access_key']);
                    }
                    $new['destinations']['mega']['bucket'] = trim((string)($m['bucket'] ?? ''));
                    $new['destinations']['mega']['prefix'] = trim((string)($m['prefix'] ?? 'safevault/'));
                    $new['destinations']['mega']['rclone_remote'] = trim((string)($m['rclone_remote'] ?? 'mega:SafeVaultBackups'));
                }
            }
            if (isset($input['notifications']) && is_array($input['notifications'])) {
                $n = $input['notifications'];
                $new['notifications']['email_enabled'] = !empty($n['email_enabled']);
                $new['notifications']['email_to'] = trim((string)($n['email_to'] ?? ''));
                $new['notifications']['telegram_enabled'] = !empty($n['telegram_enabled']);
                if (isset($n['telegram_bot_token']) && (string)$n['telegram_bot_token'] !== '') {
                    $new['notifications']['telegram_bot_token'] = trim((string)$n['telegram_bot_token']);
                }
                $new['notifications']['telegram_chat_id'] = trim((string)($n['telegram_chat_id'] ?? ''));
                $new['notifications']['webhook_enabled'] = !empty($n['webhook_enabled']);
                $new['notifications']['webhook_url'] = trim((string)($n['webhook_url'] ?? ''));
            }

            Config::save($new);
            Logger::info('Pengaturan SafeVault diperbarui oleh admin.');
            safevault_json(['ok' => true, 'message' => 'Pengaturan berhasil disimpan dengan aman.']);

        case 'auto_detect_db':
            $rootPath = trim((string)($input['root_path'] ?? $config['target']['root_path'] ?? dirname(SAFEVAULT_ROOT)));
            $result = DatabaseEngine::autoDetectFromPath($rootPath);
            safevault_json(['ok' => true, 'result' => $result]);

        case 'test_db':
            $dbCfg = $config['database'];
            if (isset($input['database']) && is_array($input['database'])) {
                $d = $input['database'];
                $dbCfg['driver'] = (string)($d['driver'] ?? $dbCfg['driver']);
                $dbCfg['host'] = trim((string)($d['host'] ?? $dbCfg['host']));
                $dbCfg['port'] = (int)($d['port'] ?? $dbCfg['port']);
                $dbCfg['name'] = trim((string)($d['name'] ?? $dbCfg['name']));
                $dbCfg['user'] = trim((string)($d['user'] ?? $dbCfg['user']));
                if (!empty($d['password'])) {
                    $dbCfg['password'] = (string)$d['password'];
                }
            }
            $engine = new DatabaseEngine($dbCfg);
            safevault_json($engine->testConnection());

        case 'test_cloud':
            $provider = (string)($input['provider'] ?? '');
            $manager = new BackupManager($config);
            $driver = $manager->getStorageByCode($provider);
            safevault_json($driver->testConnection());

        case 'gdrive_auth_url':
            $clientId = trim((string)($config['destinations']['gdrive']['client_id'] ?? ''));
            if ($clientId === '') {
                safevault_json(['ok' => false, 'error' => 'Simpan Client ID dan Client Secret Google Drive terlebih dahulu.'], 422);
            }
            $state = bin2hex(random_bytes(16));
            $_SESSION['gdrive_oauth_state'] = $state;
            $redirect = safevault_base_url() . '/oauth-callback.php';
            $url = GoogleDriveStorage::buildAuthUrl($clientId, $redirect, $state);
            safevault_json(['ok' => true, 'auth_url' => $url]);

        case 'run_backup':
            if ($method !== 'POST') {
                safevault_json(['ok' => false, 'error' => 'Metode harus POST.'], 405);
            }
            $manager = new BackupManager($config);
            $res = $manager->runBackup('manual');
            safevault_json($res);

        case 'list_backups':
            $manager = new BackupManager($config);
            $res = $manager->listAllBackups();
            safevault_json(['ok' => true, 'backups' => $res['items'], 'errors' => $res['errors']]);

        case 'restore_backup':
            if ($method !== 'POST') {
                safevault_json(['ok' => false, 'error' => 'Metode harus POST.'], 405);
            }
            $provider = (string)($input['provider'] ?? '');
            $remoteId = (string)($input['id'] ?? '');
            $remoteName = (string)($input['name'] ?? '');
            $restoreFiles = !empty($input['restore_files']);
            $restoreDb = !empty($input['restore_database']);
            $passphrase = isset($input['passphrase']) ? (string)$input['passphrase'] : null;

            $manager = new BackupManager($config);
            $res = $manager->restoreBackup($provider, $remoteId, $remoteName, $restoreFiles, $restoreDb, $passphrase, true);
            safevault_json($res);

        case 'delete_backup':
            if ($method !== 'POST') {
                safevault_json(['ok' => false, 'error' => 'Metode harus POST.'], 405);
            }
            $provider = (string)($input['provider'] ?? '');
            $remoteId = (string)($input['id'] ?? '');
            $manager = new BackupManager($config);
            $manager->getStorageByCode($provider)->delete($remoteId);
            Logger::info('Arsip backup dihapus dari cloud.', ['provider' => $provider, 'id' => $remoteId]);
            safevault_json(['ok' => true, 'message' => 'Arsip backup berhasil dihapus dari cloud.']);

        case 'logs':
            safevault_json(['ok' => true, 'logs' => Logger::recent(60)]);

        default:
            safevault_json(['ok' => false, 'error' => 'Aksi API tidak dikenal.'], 404);
    }
} catch (\Throwable $e) {
    Logger::error('Kesalahan API: ' . $e->getMessage(), ['action' => $action]);
    safevault_json(['ok' => false, 'error' => $e->getMessage()], 500);
}
