<?php
declare(strict_types=1);

namespace SafeVault;

use RuntimeException;

/**
 * Mesin Enkripsi AES-256-GCM untuk kredensial dan file arsip backup.
 */
class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private const FILE_MAGIC = 'SVLT01';
    private const CHUNK_SIZE = 1048576; // 1 MB per blok streaming

    /**
     * Membuat atau memuat master key lokal 32 byte untuk mengamankan file konfigurasi.
     */
    public static function getMasterKey(): string
    {
        $keyFile = SAFEVAULT_CONFIG_DIR . '/.master.key';
        if (is_file($keyFile)) {
            $raw = trim((string)file_get_contents($keyFile));
            $decoded = base64_decode($raw, true);
            if ($decoded !== false && strlen($decoded) === 32) {
                return $decoded;
            }
        }
        $key = random_bytes(32);
        file_put_contents($keyFile, base64_encode($key), LOCK_EX);
        @chmod($keyFile, 0600);
        return $key;
    }

    /**
     * Enkripsi teks/string menggunakan AES-256-GCM.
     */
    public static function encryptString(string $plaintext, ?string $key = null): string
    {
        $key = $key ?? self::getMasterKey();
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ciphertext === false) {
            throw new RuntimeException('Gagal mengenkripsi data konfigurasi.');
        }
        return base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Dekripsi teks/string hasil encryptString.
     */
    public static function decryptString(string $encoded, ?string $key = null): string
    {
        $key = $key ?? self::getMasterKey();
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) < 28) {
            throw new RuntimeException('Format data terenkripsi tidak valid.');
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plaintext === false) {
            throw new RuntimeException('Gagal mendekripsi data. Kunci enkripsi mungkin berbeda.');
        }
        return $plaintext;
    }

    /**
     * Enkripsi file backup secara bertahap (chunked) agar hemat memori di Shared Hosting.
     */
    public static function encryptFile(string $sourcePath, string $destPath, string $passphrase): void
    {
        if (!is_file($sourcePath)) {
            throw new RuntimeException('File sumber tidak ditemukan untuk dienkripsi.');
        }
        $salt = random_bytes(16);
        $key = hash_pbkdf2('sha256', $passphrase, $salt, 100000, 32, true);

        $in = fopen($sourcePath, 'rb');
        $out = fopen($destPath, 'wb');
        if (!$in || !$out) {
            throw new RuntimeException('Gagal membuka stream file enkripsi.');
        }

        try {
            fwrite($out, self::FILE_MAGIC . $salt);
            while (!feof($in)) {
                $chunk = fread($in, self::CHUNK_SIZE);
                if ($chunk === '' || $chunk === false) {
                    break;
                }
                $iv = random_bytes(12);
                $tag = '';
                $enc = openssl_encrypt($chunk, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
                if ($enc === false) {
                    throw new RuntimeException('Proses enkripsi blok file gagal.');
                }
                fwrite($out, pack('N', strlen($enc)) . $iv . $tag . $enc);
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /**
     * Dekripsi file backup (.svenc) kembali menjadi file ZIP asli.
     */
    public static function decryptFile(string $sourcePath, string $destPath, string $passphrase): void
    {
        if (!is_file($sourcePath)) {
            throw new RuntimeException('File terenkripsi tidak ditemukan.');
        }
        $in = fopen($sourcePath, 'rb');
        $out = fopen($destPath, 'wb');
        if (!$in || !$out) {
            throw new RuntimeException('Gagal membuka stream file dekripsi.');
        }

        try {
            $header = fread($in, 22);
            if ($header === false || strlen($header) !== 22 || substr($header, 0, 6) !== self::FILE_MAGIC) {
                throw new RuntimeException('File bukan format arsip terenkripsi SafeVault yang valid.');
            }
            $salt = substr($header, 6, 16);
            $key = hash_pbkdf2('sha256', $passphrase, $salt, 100000, 32, true);

            while (!feof($in)) {
                $lenBin = fread($in, 4);
                if ($lenBin === '' || $lenBin === false) {
                    break;
                }
                if (strlen($lenBin) !== 4) {
                    throw new RuntimeException('Header blok file terenkripsi rusak.');
                }
                $unpacked = unpack('Nlen', $lenBin);
                $encLen = (int)$unpacked['len'];
                $iv = fread($in, 12);
                $tag = fread($in, 16);
                $enc = fread($in, $encLen);
                if ($iv === false || $tag === false || $enc === false || strlen($enc) !== $encLen) {
                    throw new RuntimeException('Data blok terenkripsi tidak lengkap.');
                }
                $plain = openssl_decrypt($enc, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
                if ($plain === false) {
                    throw new RuntimeException('Kata sandi enkripsi salah atau file backup rusak.');
                }
                fwrite($out, $plain);
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }
}
