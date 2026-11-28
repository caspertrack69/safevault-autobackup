<?php
declare(strict_types=1);

namespace SafeVault\Storage;

use RuntimeException;

/**
 * Klien S3-Compatible Pure-PHP dengan AWS Signature Version 4.
 * Digunakan oleh Cloudflare R2 dan MEGA S4 tanpa ketergantungan SDK eksternal.
 */
class S3Signer
{
    private string $endpoint;
    private string $region;
    private string $accessKey;
    private string $secretKey;
    private string $bucket;
    private string $prefix;

    public function __construct(
        string $endpoint,
        string $region,
        string $accessKey,
        string $secretKey,
        string $bucket,
        string $prefix = 'safevault/'
    ) {
        $this->endpoint = rtrim($endpoint, '/');
        $this->region = $region !== '' ? $region : 'auto';
        $this->accessKey = trim($accessKey);
        $this->secretKey = trim($secretKey);
        $this->bucket = trim($bucket);
        $this->prefix = trim($prefix, '/');
        if ($this->prefix !== '') {
            $this->prefix .= '/';
        }
    }

    public function testConnection(): array
    {
        try {
            $res = $this->request('GET', '/' . rawurlencode($this->bucket), ['list-type' => '2', 'max-keys' => '1']);
            if ($res['status'] >= 200 && $res['status'] < 300) {
                return ['ok' => true, 'message' => 'Koneksi bucket "' . $this->bucket . '" berhasil terhubung.'];
            }
            return ['ok' => false, 'message' => 'Gagal mengakses bucket (HTTP ' . $res['status'] . '). Periksa kredensial dan nama bucket.'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    public function uploadFile(string $localPath, string $remoteFilename): array
    {
        if (!is_file($localPath)) {
            throw new RuntimeException('File lokal tidak ditemukan untuk diunggah.');
        }
        $key = $this->prefix . ltrim($remoteFilename, '/');
        $uri = '/' . rawurlencode($this->bucket) . '/' . $this->encodePath($key);
        $payloadHash = hash_file('sha256', $localPath);
        $size = (int)filesize($localPath);

        $res = $this->request('PUT', $uri, [], $localPath, $payloadHash, 'application/octet-stream');
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new RuntimeException('Gagal mengunggah ke S3 storage (HTTP ' . $res['status'] . '): ' . substr($res['body'], 0, 200));
        }

        return [
            'id' => $key,
            'name' => $remoteFilename,
            'size' => $size,
        ];
    }

    public function listObjects(string $providerCode): array
    {
        $query = ['list-type' => '2'];
        if ($this->prefix !== '') {
            $query['prefix'] = $this->prefix;
        }
        $res = $this->request('GET', '/' . rawurlencode($this->bucket), $query);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new RuntimeException('Gagal membaca daftar backup (HTTP ' . $res['status'] . ').');
        }

        $xml = @simplexml_load_string($res['body']);
        if ($xml === false) {
            return [];
        }

        $items = [];
        foreach ($xml->Contents ?? [] as $obj) {
            $key = (string)$obj->Key;
            $name = basename($key);
            if ($name === '' || str_ends_with($key, '/')) {
                continue;
            }
            if (!str_ends_with($name, '.zip') && !str_ends_with($name, '.svenc')) {
                continue;
            }
            $items[] = [
                'id' => $key,
                'name' => $name,
                'size' => (int)$obj->Size,
                'created_at' => (string)$obj->LastModified,
                'provider' => $providerCode,
            ];
        }

        usort($items, static fn(array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));
        return $items;
    }

    public function downloadFile(string $remoteKey, string $localDestPath): void
    {
        $uri = '/' . rawurlencode($this->bucket) . '/' . $this->encodePath($remoteKey);
        $res = $this->request('GET', $uri, [], null, null, null, $localDestPath);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new RuntimeException('Gagal mengunduh file backup dari cloud (HTTP ' . $res['status'] . ').');
        }
    }

    public function deleteObject(string $remoteKey): void
    {
        $uri = '/' . rawurlencode($this->bucket) . '/' . $this->encodePath($remoteKey);
        $res = $this->request('DELETE', $uri);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new RuntimeException('Gagal menghapus objek lama dari cloud (HTTP ' . $res['status'] . ').');
        }
    }

    private function request(
        string $method,
        string $canonicalUri,
        array $query = [],
        ?string $uploadFilePath = null,
        ?string $payloadHash = null,
        ?string $contentType = null,
        ?string $downloadToPath = null
    ): array {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Ekstensi PHP cURL tidak aktif di server ini.');
        }

        $parsed = parse_url($this->endpoint);
        $host = $parsed['host'] ?? '';
        if (isset($parsed['port'])) {
            $host .= ':' . $parsed['port'];
        }
        if ($host === '') {
            throw new RuntimeException('URL endpoint S3 tidak valid.');
        }

        ksort($query);
        $queryParts = [];
        foreach ($query as $k => $v) {
            $queryParts[] = rawurlencode((string)$k) . '=' . rawurlencode((string)$v);
        }
        $canonicalQuery = implode('&', $queryParts);

        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $payloadHash = $payloadHash ?? hash('sha256', '');

        $headers = [
            'host' => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
        ];
        if ($contentType !== null) {
            $headers['content-type'] = $contentType;
        }
        ksort($headers);

        $canonicalHeaders = '';
        $signedHeaderNames = [];
        foreach ($headers as $k => $v) {
            $canonicalHeaders .= $k . ':' . trim($v) . "\n";
            $signedHeaderNames[] = $k;
        }
        $signedHeaders = implode(';', $signedHeaderNames);

        $canonicalRequest = implode("\n", [
            $method,
            $canonicalUri,
            $canonicalQuery,
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $credentialScope = "{$dateStamp}/{$this->region}/s3/aws4_request";
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $credentialScope,
            hash('sha256', $canonicalRequest),
        ]);

        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $this->secretKey, true);
        $kRegion = hash_hmac('sha256', $this->region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $authHeader = "AWS4-HMAC-SHA256 Credential={$this->accessKey}/{$credentialScope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

        $curlHeaders = [
            'Host: ' . $host,
            'x-amz-content-sha256: ' . $payloadHash,
            'x-amz-date: ' . $amzDate,
            'Authorization: ' . $authHeader,
        ];
        if ($contentType !== null) {
            $curlHeaders[] = 'Content-Type: ' . $contentType;
        }

        $url = $this->endpoint . $canonicalUri . ($canonicalQuery !== '' ? '?' . $canonicalQuery : '');
        $ch = curl_init($url);

        $uploadHandle = null;
        $downloadHandle = null;

        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $curlHeaders);
        curl_setopt($ch, CURLOPT_TIMEOUT, 600);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 20);

        if ($uploadFilePath !== null) {
            $uploadHandle = fopen($uploadFilePath, 'rb');
            curl_setopt($ch, CURLOPT_UPLOAD, true);
            curl_setopt($ch, CURLOPT_INFILE, $uploadHandle);
            curl_setopt($ch, CURLOPT_INFILESIZE, (int)filesize($uploadFilePath));
        }

        if ($downloadToPath !== null) {
            $downloadHandle = fopen($downloadToPath, 'wb');
            curl_setopt($ch, CURLOPT_FILE, $downloadHandle);
        } else {
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        }

        $body = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($uploadHandle) {
            fclose($uploadHandle);
        }
        if ($downloadHandle) {
            fclose($downloadHandle);
        }

        if ($err !== '') {
            throw new RuntimeException('Kesalahan koneksi cURL: ' . $err);
        }

        return [
            'status' => $status,
            'body' => is_string($body) ? $body : '',
        ];
    }

    private function encodePath(string $key): string
    {
        $segments = explode('/', ltrim($key, '/'));
        return implode('/', array_map('rawurlencode', $segments));
    }
}
