<?php
declare(strict_types=1);

/**
 * SafeVault AutoBackup Bootstrap
 * Inisialisasi aplikasi, keamanan sesi, CSRF, dan autoloader internal.
 */

if (!defined('SAFEVAULT_ROOT')) {
    define('SAFEVAULT_ROOT', dirname(__DIR__));
}

define('SAFEVAULT_VERSION', '1.0.0');
define('SAFEVAULT_STORAGE', SAFEVAULT_ROOT . '/storage');
define('SAFEVAULT_CONFIG_DIR', SAFEVAULT_STORAGE . '/config');
define('SAFEVAULT_TEMP_DIR', SAFEVAULT_STORAGE . '/temp');
define('SAFEVAULT_LOG_DIR', SAFEVAULT_STORAGE . '/logs');

// Pastikan direktori kerja tersedia
foreach ([SAFEVAULT_STORAGE, SAFEVAULT_CONFIG_DIR, SAFEVAULT_TEMP_DIR, SAFEVAULT_LOG_DIR] as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
}

// Autoloader internal untuk kelas di folder core/
spl_autoload_register(static function (string $class): void {
    $prefix = 'SafeVault\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $parts = explode('\\', $relative);
    if (count($parts) === 2 && $parts[0] === 'Storage') {
        $file = SAFEVAULT_ROOT . '/core/storage/' . $parts[1] . '.php';
    } else {
        $file = SAFEVAULT_ROOT . '/core/' . implode('/', $parts) . '.php';
    }
    if (is_file($file)) {
        require_once $file;
    }
});

// Mulai sesi yang aman untuk permintaan web (bukan CLI)
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name('SAFEVAULT_SID');
    session_start();
}

/**
 * Menghasilkan atau mengambil token CSRF sesi saat ini.
 */
function safevault_csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['csrf_token'];
}

/**
 * Memvalidasi token CSRF dari header atau body.
 */
function safevault_verify_csrf(?string $token): bool
{
    if (empty($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    return hash_equals((string)$_SESSION['csrf_token'], $token);
}

/**
 * Mengirim respons JSON standar.
 */
function safevault_json(array $payload, int $statusCode = 200): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Mendeteksi URL dasar aplikasi saat ini.
 */
function safevault_base_url(): string
{
    if (PHP_SAPI === 'cli') {
        return '';
    }
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    $scheme = $isHttps ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    return $scheme . '://' . $host . $scriptDir;
}

/**
 * Format ukuran byte menjadi teks ramah pengguna (KB, MB, GB).
 */
function safevault_format_bytes(int|float $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max(0, (float)$bytes);
    $pow = $bytes > 0 ? (int)floor(log($bytes, 1024)) : 0;
    $pow = min($pow, count($units) - 1);
    $value = $bytes / (1024 ** $pow);
    return number_format($value, $pow === 0 ? 0 : 2) . ' ' . $units[$pow];
}
