<?php
declare(strict_types=1);

namespace SafeVault;

/**
 * Pengelola konfigurasi terenkripsi untuk SafeVault AutoBackup.
 */
class Config
{
    private const FILE_PATH = SAFEVAULT_CONFIG_DIR . '/settings.enc.json';

    /**
     * Struktur konfigurasi bawaan yang ramah pengguna non-IT.
     */
    public static function defaults(): array
    {
        return [
            'installed' => false,
            'site_name' => 'Website Saya',
            'timezone' => 'Asia/Jakarta',
            'cron_token' => bin2hex(random_bytes(20)),
            'admin' => [
                'username' => '',
                'password_hash' => '',
            ],
            'target' => [
                'preset' => 'wordpress',
                'root_path' => dirname(SAFEVAULT_ROOT),
                'include_files' => true,
                'include_database' => true,
                'exclude_patterns' => [
                    'safevault-autobackup',
                    'safevault',
                    'node_modules',
                    '.git',
                    'cache',
                    'tmp',
                    'temp',
                    '*.log',
                ],
            ],
            'database' => [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => 3306,
                'name' => '',
                'user' => '',
                'password' => '',
                'charset' => 'utf8mb4',
            ],
            'schedule' => [
                'enabled' => true,
                'frequency' => 'daily',
                'retention_count' => 7,
                'last_run_at' => null,
                'last_status' => null,
            ],
            'encryption' => [
                'enabled' => false,
                'passphrase' => '',
            ],
            'destinations' => [
                'gdrive' => [
                    'enabled' => false,
                    'client_id' => '',
                    'client_secret' => '',
                    'refresh_token' => '',
                    'folder_id' => '',
                    'folder_name' => 'SafeVault Backups',
                ],
                'r2' => [
                    'enabled' => false,
                    'account_id' => '',
                    'access_key_id' => '',
                    'secret_access_key' => '',
                    'bucket' => '',
                    'prefix' => 'safevault/',
                ],
                'mega' => [
                    'enabled' => false,
                    'mode' => 's4', // s4 (S3-compatible, Hosting & VPS) atau rclone (MEGA Cloud Drive di VPS)
                    'endpoint' => 'https://s3.eu-central-1.s4.mega.io',
                    'region' => 'eu-central-1',
                    'access_key_id' => '',
                    'secret_access_key' => '',
                    'bucket' => '',
                    'prefix' => 'safevault/',
                    'rclone_remote' => 'mega:SafeVaultBackups',
                ],
            ],
            'notifications' => [
                'email_enabled' => false,
                'email_to' => '',
                'telegram_enabled' => false,
                'telegram_bot_token' => '',
                'telegram_chat_id' => '',
                'webhook_enabled' => false,
                'webhook_url' => '',
            ],
        ];
    }

    /**
     * Memuat konfigurasi dari disk dan mendekripsinya.
     */
    public static function load(): array
    {
        $defaults = self::defaults();
        if (!is_file(self::FILE_PATH)) {
            return $defaults;
        }
        $raw = trim((string)file_get_contents(self::FILE_PATH));
        if ($raw === '') {
            return $defaults;
        }
        try {
            $json = Crypto::decryptString($raw);
            $data = json_decode($json, true);
            if (!is_array($data)) {
                return $defaults;
            }
            return self::mergeRecursive($defaults, $data);
        } catch (\Throwable $e) {
            return $defaults;
        }
    }

    /**
     * Menyimpan konfigurasi dalam kondisi terenkripsi AES-256-GCM.
     */
    public static function save(array $config): void
    {
        $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $encrypted = Crypto::encryptString((string)$json);
        file_put_contents(self::FILE_PATH, $encrypted, LOCK_EX);
        @chmod(self::FILE_PATH, 0600);
    }

    /**
     * Mengembalikan versi konfigurasi aman untuk dikirim ke UI (menyembunyikan rahasia).
     */
    public static function sanitizeForUi(array $config): array
    {
        $safe = $config;
        unset($safe['admin']['password_hash']);

        $mask = static fn(string $val): string => $val !== '' ? '********' : '';
        $safe['database']['password_set'] = ($config['database']['password'] ?? '') !== '';
        $safe['database']['password'] = '';

        $safe['encryption']['passphrase_set'] = ($config['encryption']['passphrase'] ?? '') !== '';
        $safe['encryption']['passphrase'] = '';

        $safe['destinations']['gdrive']['client_secret_set'] = ($config['destinations']['gdrive']['client_secret'] ?? '') !== '';
        $safe['destinations']['gdrive']['client_secret'] = '';
        $safe['destinations']['gdrive']['connected'] = ($config['destinations']['gdrive']['refresh_token'] ?? '') !== '';
        $safe['destinations']['gdrive']['refresh_token'] = $mask((string)($config['destinations']['gdrive']['refresh_token'] ?? ''));

        $safe['destinations']['r2']['secret_set'] = ($config['destinations']['r2']['secret_access_key'] ?? '') !== '';
        $safe['destinations']['r2']['secret_access_key'] = '';

        $safe['destinations']['mega']['secret_set'] = ($config['destinations']['mega']['secret_access_key'] ?? '') !== '';
        $safe['destinations']['mega']['secret_access_key'] = '';

        $safe['notifications']['telegram_token_set'] = ($config['notifications']['telegram_bot_token'] ?? '') !== '';
        $safe['notifications']['telegram_bot_token'] = '';

        return $safe;
    }

    private static function mergeRecursive(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key]) && !array_is_list($value)) {
                $base[$key] = self::mergeRecursive($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }
        return $base;
    }
}
