#!/usr/bin/env bash
set -euo pipefail

# Installer 1-Perintah untuk VPS Linux (Ubuntu, Debian, AlmaLinux, Rocky)
# Mengatur izin folder storage dan memasang jadwal cron otomatis setiap pukul 02:00 pagi.

APP_DIR="$(cd "$(dirname "$0")" && pwd)"
PHP_BIN="$(command -v php || true)"

if [ -z "$PHP_BIN" ]; then
    echo "PHP belum terpasang di VPS ini. Pasang PHP 8+ terlebih dahulu."
    exit 1
fi

echo "Menyiapkan folder kerja SafeVault di: $APP_DIR"
mkdir -p "$APP_DIR/storage/config" "$APP_DIR/storage/temp" "$APP_DIR/storage/logs"
chmod 750 "$APP_DIR/storage" "$APP_DIR/storage/config" "$APP_DIR/storage/temp" "$APP_DIR/storage/logs"

CRON_LINE="0 2 * * * $PHP_BIN $APP_DIR/cron.php >/dev/null 2>&1"

if crontab -l 2>/dev/null | grep -Fq "$APP_DIR/cron.php"; then
    echo "Jadwal cron SafeVault sudah terpasang sebelumnya."
else
    (crontab -l 2>/dev/null || true; echo "$CRON_LINE") | crontab -
    echo "Jadwal cron otomatis berhasil dipasang (setiap hari pukul 02:00)."
fi

echo "Selesai. Buka SafeVault melalui browser untuk menyelesaikan Wizard 3 Langkah."
