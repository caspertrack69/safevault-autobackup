<?php
declare(strict_types=1);

namespace SafeVault;

/**
 * Pengirim notifikasi status backup ke Telegram, Email, dan Webhook.
 */
class Notifier
{
    public static function send(array $config, string $title, string $body, bool $isSuccess = true): void
    {
        $notif = $config['notifications'] ?? [];
        $site = (string)($config['site_name'] ?? 'Website');
        $prefix = $isSuccess ? '[BERHASIL]' : '[PERINGATAN]';
        $fullText = "{$prefix} {$title}\nWebsite: {$site}\nWaktu: " . date('d M Y H:i:s') . "\n\n{$body}";

        if (!empty($notif['telegram_enabled']) && !empty($notif['telegram_bot_token']) && !empty($notif['telegram_chat_id'])) {
            self::sendTelegram((string)$notif['telegram_bot_token'], (string)$notif['telegram_chat_id'], $fullText);
        }

        if (!empty($notif['email_enabled']) && !empty($notif['email_to'])) {
            self::sendEmail((string)$notif['email_to'], "{$prefix} {$title} ({$site})", $fullText);
        }

        if (!empty($notif['webhook_enabled']) && !empty($notif['webhook_url'])) {
            self::sendWebhook((string)$notif['webhook_url'], [
                'site' => $site,
                'status' => $isSuccess ? 'success' : 'error',
                'title' => $title,
                'message' => $body,
                'timestamp' => date('c'),
            ]);
        }
    }

    private static function sendTelegram(string $botToken, string $chatId, string $text): void
    {
        if (!function_exists('curl_init')) {
            return;
        }
        $ch = curl_init("https://api.telegram.org/bot{$botToken}/sendMessage");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_POSTFIELDS => http_build_query([
                'chat_id' => $chatId,
                'text' => $text,
            ]),
        ]);
        @curl_exec($ch);
        curl_close($ch);
    }

    private static function sendEmail(string $to, string $subject, string $body): void
    {
        $headers = "Content-Type: text/plain; charset=UTF-8\r\nX-Mailer: SafeVault-AutoBackup";
        @mail($to, $subject, $body, $headers);
    }

    private static function sendWebhook(string $url, array $payload): void
    {
        if (!function_exists('curl_init')) {
            return;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        ]);
        @curl_exec($ch);
        curl_close($ch);
    }
}
