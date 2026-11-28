<?php
declare(strict_types=1);

namespace SafeVault\Storage;

use RuntimeException;

/**
 * Konektor MEGA (MegaDrive).
 * Mendukung 2 mode:
 * 1. Mode "s4" (MEGA S4 S3-Compatible): berjalan 100% di Shared Hosting dan VPS via Pure-PHP cURL.
 * 2. Mode "rclone" (MEGA Cloud Drive Personal/Pro): berjalan di VPS yang memiliki binary rclone.
 */
class MegaStorage implements StorageInterface
{
    private string $mode;
    private ?S3Signer $s3Client = null;
    private string $rcloneRemote = '';

    public function __construct(array $cfg)
    {
        $this->mode = (string)($cfg['mode'] ?? 's4');

        if ($this->mode === 'rclone') {
            $this->rcloneRemote = rtrim(trim((string)($cfg['rclone_remote'] ?? '')), '/');
            if ($this->rcloneRemote === '') {
                throw new RuntimeException('Nama remote rclone MEGA belum diisi (contoh: mega:SafeVaultBackups).');
            }
            if (!function_exists('exec')) {
                throw new RuntimeException('Fungsi exec() dinonaktifkan di hosting ini. Gunakan mode MEGA S4 untuk Shared Hosting.');
            }
            return;
        }

        $endpoint = trim((string)($cfg['endpoint'] ?? 'https://s3.eu-central-1.s4.mega.io'));
        $region = trim((string)($cfg['region'] ?? 'eu-central-1'));
        $accessKey = trim((string)($cfg['access_key_id'] ?? ''));
        $secretKey = trim((string)($cfg['secret_access_key'] ?? ''));
        $bucket = trim((string)($cfg['bucket'] ?? ''));
        $prefix = (string)($cfg['prefix'] ?? 'safevault/');

        if ($accessKey === '' || $secretKey === '' || $bucket === '') {
            throw new RuntimeException('Pengaturan MEGA S4 belum lengkap (Access Key, Secret Key, dan Bucket wajib diisi).');
        }

        $this->s3Client = new S3Signer($endpoint, $region, $accessKey, $secretKey, $bucket, $prefix);
    }

    public function getName(): string
    {
        return 'MEGA (MegaDrive)';
    }

    public function getCode(): string
    {
        return 'mega';
    }

    public function testConnection(): array
    {
        if ($this->mode === 's4' && $this->s3Client !== null) {
            return $this->s3Client->testConnection();
        }

        $cmd = 'rclone lsd ' . escapeshellarg($this->rcloneRemote) . ' 2>&1';
        $out = [];
        $code = 0;
        @exec($cmd, $out, $code);
        if ($code === 0) {
            return ['ok' => true, 'message' => 'Koneksi MEGA via rclone (' . $this->rcloneRemote . ') berhasil.'];
        }
        return ['ok' => false, 'message' => 'Gagal terhubung ke rclone MEGA: ' . implode(' ', array_slice($out, 0, 3))];
    }

    public function upload(string $localPath, string $remoteFilename): array
    {
        if ($this->mode === 's4' && $this->s3Client !== null) {
            return $this->s3Client->uploadFile($localPath, $remoteFilename);
        }

        $dest = $this->rcloneRemote . '/' . ltrim($remoteFilename, '/');
        $cmd = 'rclone copyto ' . escapeshellarg($localPath) . ' ' . escapeshellarg($dest) . ' 2>&1';
        $out = [];
        $code = 0;
        @exec($cmd, $out, $code);
        if ($code !== 0) {
            throw new RuntimeException('Unggah MEGA via rclone gagal: ' . implode(' ', array_slice($out, 0, 3)));
        }

        return [
            'id' => $remoteFilename,
            'name' => $remoteFilename,
            'size' => (int)filesize($localPath),
        ];
    }

    public function listBackups(): array
    {
        if ($this->mode === 's4' && $this->s3Client !== null) {
            return $this->s3Client->listObjects('mega');
        }

        $cmd = 'rclone lsjson ' . escapeshellarg($this->rcloneRemote) . ' 2>&1';
        $out = [];
        $code = 0;
        @exec($cmd, $out, $code);
        if ($code !== 0) {
            throw new RuntimeException('Gagal membaca daftar file MEGA via rclone.');
        }
        $rows = json_decode(implode("\n", $out), true);
        if (!is_array($rows)) {
            return [];
        }

        $items = [];
        foreach ($rows as $row) {
            if (!empty($row['IsDir'])) {
                continue;
            }
            $name = (string)($row['Name'] ?? '');
            if (!str_ends_with($name, '.zip') && !str_ends_with($name, '.svenc')) {
                continue;
            }
            $items[] = [
                'id' => $name,
                'name' => $name,
                'size' => (int)($row['Size'] ?? 0),
                'created_at' => (string)($row['ModTime'] ?? ''),
                'provider' => 'mega',
            ];
        }

        usort($items, static fn(array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));
        return $items;
    }

    public function download(string $remoteIdOrName, string $localDestPath): void
    {
        if ($this->mode === 's4' && $this->s3Client !== null) {
            $this->s3Client->downloadFile($remoteIdOrName, $localDestPath);
            return;
        }

        $src = $this->rcloneRemote . '/' . ltrim($remoteIdOrName, '/');
        $cmd = 'rclone copyto ' . escapeshellarg($src) . ' ' . escapeshellarg($localDestPath) . ' 2>&1';
        $out = [];
        $code = 0;
        @exec($cmd, $out, $code);
        if ($code !== 0) {
            throw new RuntimeException('Unduh file dari MEGA gagal: ' . implode(' ', array_slice($out, 0, 3)));
        }
    }

    public function delete(string $remoteIdOrName): void
    {
        if ($this->mode === 's4' && $this->s3Client !== null) {
            $this->s3Client->deleteObject($remoteIdOrName);
            return;
        }

        $target = $this->rcloneRemote . '/' . ltrim($remoteIdOrName, '/');
        $cmd = 'rclone deletefile ' . escapeshellarg($target) . ' 2>&1';
        $out = [];
        $code = 0;
        @exec($cmd, $out, $code);
        if ($code !== 0) {
            throw new RuntimeException('Gagal menghapus file lama di MEGA: ' . implode(' ', array_slice($out, 0, 3)));
        }
    }
}
