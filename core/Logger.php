<?php
declare(strict_types=1);

namespace SafeVault;

/**
 * Pencatat aktivitas terstruktur (JSONL) untuk memantau backup dan pemulihan.
 */
class Logger
{
    private const LOG_FILE = SAFEVAULT_LOG_DIR . '/activity.jsonl';
    private const MAX_LINES = 500;

    public static function info(string $message, array $context = []): void
    {
        self::write('INFO', $message, $context);
    }

    public static function success(string $message, array $context = []): void
    {
        self::write('SUCCESS', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::write('WARNING', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('ERROR', $message, $context);
    }

    private static function write(string $level, string $message, array $context): void
    {
        $entry = [
            'time' => date('Y-m-d H:i:s'),
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ];
        $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        file_put_contents(self::LOG_FILE, $line, FILE_APPEND | LOCK_EX);
        self::trimIfNeeded();
    }

    /**
     * Membaca riwayat log terbaru untuk ditampilkan di dashboard.
     */
    public static function recent(int $limit = 50): array
    {
        if (!is_file(self::LOG_FILE)) {
            return [];
        }
        $lines = @file(self::LOG_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }
        $slice = array_slice($lines, -$limit);
        $items = [];
        foreach (array_reverse($slice) as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $items[] = $decoded;
            }
        }
        return $items;
    }

    private static function trimIfNeeded(): void
    {
        if (!is_file(self::LOG_FILE) || filesize(self::LOG_FILE) < 262144) {
            return;
        }
        $lines = @file(self::LOG_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($lines) && count($lines) > self::MAX_LINES) {
            $kept = array_slice($lines, -self::MAX_LINES);
            file_put_contents(self::LOG_FILE, implode(PHP_EOL, $kept) . PHP_EOL, LOCK_EX);
        }
    }
}
