<?php
declare(strict_types=1);

namespace SafeVault\Storage;

use RuntimeException;

/**
 * Konektor Google Drive API v3 (Pure-PHP cURL, OAuth2 + Resumable Upload).
 * Berjalan lancar di Shared Hosting maupun VPS tanpa perlu Google SDK.
 */
class GoogleDriveStorage implements StorageInterface
{
    private string $clientId;
    private string $clientSecret;
    private string $refreshToken;
    private string $folderId;
    private string $folderName;
    private ?string $accessToken = null;

    public function __construct(array $cfg)
    {
        $this->clientId = trim((string)($cfg['client_id'] ?? ''));
        $this->clientSecret = trim((string)($cfg['client_secret'] ?? ''));
        $this->refreshToken = trim((string)($cfg['refresh_token'] ?? ''));
        $this->folderId = trim((string)($cfg['folder_id'] ?? ''));
        $this->folderName = trim((string)($cfg['folder_name'] ?? 'SafeVault Backups'));

        if ($this->clientId === '' || $this->clientSecret === '') {
            throw new RuntimeException('Client ID dan Client Secret Google Drive belum diisi.');
        }
    }

    public function getName(): string
    {
        return 'Google Drive';
    }

    public function getCode(): string
    {
        return 'gdrive';
    }

    /**
     * Membuat URL otorisasi OAuth2 untuk tombol 1-klik "Hubungkan Google Drive".
     */
    public static function buildAuthUrl(string $clientId, string $redirectUri, string $state): string
    {
        $params = [
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'https://www.googleapis.com/auth/drive.file',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ];
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params);
    }

    /**
     * Menukar authorization code OAuth2 menjadi refresh_token permanen.
     */
    public static function exchangeCode(string $clientId, string $clientSecret, string $code, string $redirectUri): array
    {
        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_POSTFIELDS => http_build_query([
                'code' => $code,
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'redirect_uri' => $redirectUri,
                'grant_type' => 'authorization_code',
            ]),
        ]);
        $raw = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $data = json_decode($raw, true);
        if ($status < 200 || $status >= 300 || !is_array($data) || empty($data['access_token'])) {
            throw new RuntimeException('Gagal menukar kode OAuth Google Drive: ' . ($data['error_description'] ?? $raw));
        }
        return $data;
    }

    private function getAccessToken(): string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }
        if ($this->refreshToken === '') {
            throw new RuntimeException('Akun Google Drive belum terhubung. Klik tombol Hubungkan Google Drive terlebih dahulu.');
        }

        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_POSTFIELDS => http_build_query([
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
                'refresh_token' => $this->refreshToken,
                'grant_type' => 'refresh_token',
            ]),
        ]);
        $raw = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $data = json_decode($raw, true);
        if ($status < 200 || $status >= 300 || empty($data['access_token'])) {
            throw new RuntimeException('Token akses Google Drive gagal diperbarui. Silakan hubungkan ulang akun Google Drive.');
        }

        $this->accessToken = (string)$data['access_token'];
        return $this->accessToken;
    }

    public function testConnection(): array
    {
        try {
            $token = $this->getAccessToken();
            $ch = curl_init('https://www.googleapis.com/drive/v3/about?fields=user(displayName,emailAddress)');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token],
            ]);
            $raw = (string)curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($status >= 200 && $status < 300) {
                $data = json_decode($raw, true);
                $email = $data['user']['emailAddress'] ?? 'akun terhubung';
                return ['ok' => true, 'message' => 'Google Drive aktif terhubung sebagai ' . $email . '.'];
            }
            return ['ok' => false, 'message' => 'Gagal memverifikasi Google Drive (HTTP ' . $status . ').'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Memastikan folder tujuan di Google Drive ada, atau membuatnya otomatis.
     */
    private function ensureFolderId(): string
    {
        if ($this->folderId !== '') {
            return $this->folderId;
        }
        $token = $this->getAccessToken();
        $q = "mimeType='application/vnd.google-apps.folder' and name='" . addslashes($this->folderName) . "' and trashed=false";
        $url = 'https://www.googleapis.com/drive/v3/files?' . http_build_query([
            'q' => $q,
            'fields' => 'files(id,name)',
            'pageSize' => 1,
        ]);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token],
        ]);
        $raw = (string)curl_exec($ch);
        curl_close($ch);

        $data = json_decode($raw, true);
        if (!empty($data['files'][0]['id'])) {
            $this->folderId = (string)$data['files'][0]['id'];
            return $this->folderId;
        }

        // Buat folder baru
        $ch = curl_init('https://www.googleapis.com/drive/v3/files');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json; charset=UTF-8',
            ],
            CURLOPT_POSTFIELDS => json_encode([
                'name' => $this->folderName,
                'mimeType' => 'application/vnd.google-apps.folder',
            ]),
        ]);
        $createRaw = (string)curl_exec($ch);
        curl_close($ch);
        $created = json_decode($createRaw, true);
        if (empty($created['id'])) {
            throw new RuntimeException('Gagal membuat folder backup di Google Drive.');
        }
        $this->folderId = (string)$created['id'];
        return $this->folderId;
    }

    /**
     * Mengunggah file backup ke Google Drive menggunakan Resumable Upload API.
     */
    public function upload(string $localPath, string $remoteFilename): array
    {
        if (!is_file($localPath)) {
            throw new RuntimeException('File lokal tidak ditemukan untuk diunggah ke Google Drive.');
        }

        $token = $this->getAccessToken();
        $folderId = $this->ensureFolderId();
        $size = (int)filesize($localPath);

        // Langkah 1: Inisiasi sesi resumable upload
        $metadata = json_encode([
            'name' => $remoteFilename,
            'parents' => [$folderId],
        ]);

        $uploadUrl = '';
        $ch = curl_init('https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json; charset=UTF-8',
                'X-Upload-Content-Type: application/octet-stream',
                'X-Upload-Content-Length: ' . $size,
            ],
            CURLOPT_POSTFIELDS => $metadata,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$uploadUrl): int {
                if (stripos($headerLine, 'location:') === 0) {
                    $uploadUrl = trim(substr($headerLine, 9));
                }
                return strlen($headerLine);
            },
        ]);
        curl_exec($ch);
        $initStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($initStatus < 200 || $initStatus >= 300 || $uploadUrl === '') {
            throw new RuntimeException('Gagal memulai sesi unggah Google Drive (HTTP ' . $initStatus . ').');
        }

        // Langkah 2: Kirim isi file secara streaming
        $fh = fopen($localPath, 'rb');
        $ch = curl_init($uploadUrl);
        curl_setopt_array($ch, [
            CURLOPT_PUT => true,
            CURLOPT_INFILE => $fh,
            CURLOPT_INFILESIZE => $size,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 600,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/octet-stream',
                'Content-Length: ' . $size,
            ],
        ]);
        $uploadRaw = (string)curl_exec($ch);
        $uploadStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fh);

        $uploaded = json_decode($uploadRaw, true);
        if ($uploadStatus < 200 || $uploadStatus >= 300 || empty($uploaded['id'])) {
            throw new RuntimeException('Gagal menyelesaikan unggah ke Google Drive (HTTP ' . $uploadStatus . ').');
        }

        return [
            'id' => (string)$uploaded['id'],
            'name' => $remoteFilename,
            'size' => $size,
        ];
    }

    public function listBackups(): array
    {
        $token = $this->getAccessToken();
        $folderId = $this->ensureFolderId();
        $q = "'{$folderId}' in parents and trashed=false";
        $url = 'https://www.googleapis.com/drive/v3/files?' . http_build_query([
            'q' => $q,
            'orderBy' => 'createdTime desc',
            'fields' => 'files(id,name,size,createdTime)',
            'pageSize' => 100,
        ]);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token],
        ]);
        $raw = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('Gagal membaca daftar backup dari Google Drive.');
        }

        $data = json_decode($raw, true);
        $items = [];
        foreach ($data['files'] ?? [] as $file) {
            $name = (string)($file['name'] ?? '');
            if (!str_ends_with($name, '.zip') && !str_ends_with($name, '.svenc')) {
                continue;
            }
            $items[] = [
                'id' => (string)$file['id'],
                'name' => $name,
                'size' => (int)($file['size'] ?? 0),
                'created_at' => (string)($file['createdTime'] ?? ''),
                'provider' => 'gdrive',
            ];
        }
        return $items;
    }

    public function download(string $remoteIdOrName, string $localDestPath): void
    {
        $token = $this->getAccessToken();
        $url = 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($remoteIdOrName) . '?alt=media';
        $fh = fopen($localDestPath, 'wb');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fh,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 600,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token],
        ]);
        curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fh);

        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('Gagal mengunduh file backup dari Google Drive (HTTP ' . $status . ').');
        }
    }

    public function delete(string $remoteIdOrName): void
    {
        $token = $this->getAccessToken();
        $url = 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($remoteIdOrName);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'DELETE',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token],
        ]);
        curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('Gagal menghapus file lama di Google Drive (HTTP ' . $status . ').');
        }
    }
}
