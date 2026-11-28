<?php
declare(strict_types=1);

/**
 * Runner Jadwal Otomatis (Auto-Backup Scheduler).
 * Mendukung 2 cara eksekusi:
 * 1. CLI VPS: php /path/ke/safevault-autobackup/cron.php
 * 2. Web-Cron Hosting: https://domainkamu.com/safevault/cron.php?token=TOKEN_RAHASIA
 */

require_once __DIR__ . '/core/bootstrap.php';

use SafeVault\BackupManager;
use SafeVault\Config;
use SafeVault\Logger;

$config = Config::load();
date_default_timezone_set((string)($config['timezone'] ?? 'Asia/Jakarta'));

if (empty($config['installed'])) {
    exit("SafeVault belum selesai diatur.\n");
}

$isCli = (PHP_SAPI === 'cli');
if (!$isCli) {
    $provided = (string)($_GET['token'] ?? '');
    $expected = (string)($config['cron_token'] ?? '');
    if ($expected === '' || !hash_equals($expected, $provided)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        exit("Akses ditolak: token cron tidak valid.\n");
    }
}

if (empty($config['schedule']['enabled'])) {
    $msg = "Jadwal backup otomatis sedang dijeda di pengaturan.\n";
    if ($isCli) {
        echo $msg;
    } else {
        safevault_json(['ok' => true, 'skipped' => true, 'message' => trim($msg)]);
    }
    exit(0);
}

// Cek apakah sudah waktunya berjalan sesuai frekuensi yang dipilih
$force = (!$isCli && isset($_GET['force']) && $_GET['force'] === '1')
    || ($isCli && in_array('-f', $argv ?? [], true));

$lastRun = $config['schedule']['last_run_at'] ?? null;
$freq = (string)($config['schedule']['frequency'] ?? 'daily');
$minSeconds = match ($freq) {
    '6hours' => 6 * 3600 - 300,
    '12hours' => 12 * 3600 - 300,
    'weekly' => 7 * 86400 - 300,
    'monthly' => 30 * 86400 - 300,
    default => 86400 - 300,
};

if (!$force && is_string($lastRun) && $lastRun !== '') {
    $elapsed = time() - (int)strtotime($lastRun);
    if ($elapsed < $minSeconds) {
        $msg = 'Belum memasuki jadwal berikutnya. Terakhir berjalan: ' . $lastRun;
        if ($isCli) {
            echo $msg . PHP_EOL;
        } else {
            safevault_json(['ok' => true, 'skipped' => true, 'message' => $msg]);
        }
        exit(0);
    }
}

try {
    $manager = new BackupManager($config);
    $result = $manager->runBackup($isCli ? 'cron_cli' : 'cron_web');
    if ($isCli) {
        echo 'Backup otomatis selesai: ' . $result['filename'] . ' (' . $result['size_human'] . ')' . PHP_EOL;
    } else {
        safevault_json($result);
    }
} catch (\Throwable $e) {
    Logger::error('Backup terjadwal gagal: ' . $e->getMessage());
    if ($isCli) {
        fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
    safevault_json(['ok' => false, 'error' => $e->getMessage()], 500);
}
