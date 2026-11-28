<?php
declare(strict_types=1);

/**
 * Callback OAuth2 Google Drive.
 * Menukar kode otorisasi Google menjadi refresh_token dan menyimpannya secara terenkripsi.
 */

require_once __DIR__ . '/core/bootstrap.php';

use SafeVault\Auth;
use SafeVault\Config;
use SafeVault\Logger;
use SafeVault\Storage\GoogleDriveStorage;

if (!Auth::isLoggedIn()) {
    header('Location: index.php');
    exit;
}

$code = (string)($_GET['code'] ?? '');
$state = (string)($_GET['state'] ?? '');
$expectedState = (string)($_SESSION['gdrive_oauth_state'] ?? '');
unset($_SESSION['gdrive_oauth_state']);

if ($code === '' || $expectedState === '' || !hash_equals($expectedState, $state)) {
    header('Location: index.php?oauth=failed');
    exit;
}

$config = Config::load();
$clientId = (string)($config['destinations']['gdrive']['client_id'] ?? '');
$clientSecret = (string)($config['destinations']['gdrive']['client_secret'] ?? '');
$redirectUri = safevault_base_url() . '/oauth-callback.php';

try {
    $tokens = GoogleDriveStorage::exchangeCode($clientId, $clientSecret, $code, $redirectUri);
    if (!empty($tokens['refresh_token'])) {
        $config['destinations']['gdrive']['refresh_token'] = (string)$tokens['refresh_token'];
        $config['destinations']['gdrive']['enabled'] = true;
        Config::save($config);
        Logger::success('Akun Google Drive berhasil terhubung melalui OAuth2.');
        header('Location: index.php?oauth=success');
        exit;
    }
    header('Location: index.php?oauth=no_refresh_token');
} catch (\Throwable $e) {
    Logger::error('Gagal menghubungkan Google Drive: ' . $e->getMessage());
    header('Location: index.php?oauth=error');
}
exit;
