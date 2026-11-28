<?php
declare(strict_types=1);

namespace SafeVault;

/**
 * Autentikasi admin dan pembatasan percobaan login (anti brute-force).
 */
class Auth
{
    private const RATE_FILE = SAFEVAULT_TEMP_DIR . '/login_attempts.json';
    private const MAX_ATTEMPTS = 5;
    private const LOCKOUT_SECONDS = 300;

    public static function isLoggedIn(): bool
    {
        return !empty($_SESSION['safevault_auth']) && $_SESSION['safevault_auth'] === true;
    }

    public static function requireLogin(): void
    {
        if (!self::isLoggedIn()) {
            safevault_json(['ok' => false, 'error' => 'Sesi berakhir. Silakan masuk kembali.'], 401);
        }
    }

    public static function login(string $username, string $password): array
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $rate = self::checkRateLimit($ip);
        if (!$rate['allowed']) {
            return [
                'ok' => false,
                'error' => 'Terlalu banyak percobaan gagal. Coba lagi dalam ' . $rate['wait'] . ' detik.',
            ];
        }

        $config = Config::load();
        $savedUser = (string)($config['admin']['username'] ?? '');
        $savedHash = (string)($config['admin']['password_hash'] ?? '');

        if ($savedUser !== '' && hash_equals($savedUser, $username) && password_verify($password, $savedHash)) {
            self::clearRateLimit($ip);
            session_regenerate_id(true);
            $_SESSION['safevault_auth'] = true;
            $_SESSION['safevault_user'] = $username;
            Logger::info('Admin berhasil masuk ke panel.', ['user' => $username, 'ip' => $ip]);
            return ['ok' => true];
        }

        self::recordFailure($ip);
        Logger::warning('Percobaan login gagal.', ['user' => $username, 'ip' => $ip]);
        return ['ok' => false, 'error' => 'Nama pengguna atau kata sandi salah.'];
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    private static function readAttempts(): array
    {
        if (!is_file(self::RATE_FILE)) {
            return [];
        }
        $data = json_decode((string)file_get_contents(self::RATE_FILE), true);
        return is_array($data) ? $data : [];
    }

    private static function checkRateLimit(string $ip): array
    {
        $all = self::readAttempts();
        $entry = $all[$ip] ?? null;
        if (!$entry) {
            return ['allowed' => true, 'wait' => 0];
        }
        $elapsed = time() - (int)$entry['last_attempt'];
        if ((int)$entry['count'] >= self::MAX_ATTEMPTS && $elapsed < self::LOCKOUT_SECONDS) {
            return ['allowed' => false, 'wait' => self::LOCKOUT_SECONDS - $elapsed];
        }
        return ['allowed' => true, 'wait' => 0];
    }

    private static function recordFailure(string $ip): void
    {
        $all = self::readAttempts();
        $entry = $all[$ip] ?? ['count' => 0, 'last_attempt' => 0];
        if (time() - (int)$entry['last_attempt'] > self::LOCKOUT_SECONDS) {
            $entry['count'] = 0;
        }
        $entry['count'] = (int)$entry['count'] + 1;
        $entry['last_attempt'] = time();
        $all[$ip] = $entry;
        file_put_contents(self::RATE_FILE, json_encode($all), LOCK_EX);
    }

    private static function clearRateLimit(string $ip): void
    {
        $all = self::readAttempts();
        unset($all[$ip]);
        file_put_contents(self::RATE_FILE, json_encode($all), LOCK_EX);
    }
}
