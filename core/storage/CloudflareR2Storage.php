<?php
declare(strict_types=1);

namespace SafeVault\Storage;

use RuntimeException;

/**
 * Konektor Cloudflare R2 Object Storage (bebas biaya egress, kompatibel Shared Hosting & VPS).
 */
class CloudflareR2Storage implements StorageInterface
{
    private S3Signer $client;

    public function __construct(array $cfg)
    {
        $accountId = trim((string)($cfg['account_id'] ?? ''));
        $accessKey = trim((string)($cfg['access_key_id'] ?? ''));
        $secretKey = trim((string)($cfg['secret_access_key'] ?? ''));
        $bucket = trim((string)($cfg['bucket'] ?? ''));
        $prefix = (string)($cfg['prefix'] ?? 'safevault/');

        if ($accountId === '' || $accessKey === '' || $secretKey === '' || $bucket === '') {
            throw new RuntimeException('Pengaturan Cloudflare R2 belum lengkap (Account ID, Access Key, Secret Key, Bucket wajib diisi).');
        }

        $endpoint = "https://{$accountId}.r2.cloudflarestorage.com";
        $this->client = new S3Signer($endpoint, 'auto', $accessKey, $secretKey, $bucket, $prefix);
    }

    public function getName(): string
    {
        return 'Cloudflare R2';
    }

    public function getCode(): string
    {
        return 'r2';
    }

    public function testConnection(): array
    {
        return $this->client->testConnection();
    }

    public function upload(string $localPath, string $remoteFilename): array
    {
        return $this->client->uploadFile($localPath, $remoteFilename);
    }

    public function listBackups(): array
    {
        return $this->client->listObjects('r2');
    }

    public function download(string $remoteIdOrName, string $localDestPath): void
    {
        $this->client->downloadFile($remoteIdOrName, $localDestPath);
    }

    public function delete(string $remoteIdOrName): void
    {
        $this->client->deleteObject($remoteIdOrName);
    }
}
