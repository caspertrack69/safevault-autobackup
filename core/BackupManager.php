<?php
declare(strict_types=1);

namespace SafeVault;

use RuntimeException;
use SafeVault\Storage\CloudflareR2Storage;
use SafeVault\Storage\GoogleDriveStorage;
use SafeVault\Storage\MegaStorage;
use SafeVault\Storage\StorageInterface;

/**
 * Orkestrator Utama Backup Otomatis dan Pemulihan 1-Klik SafeVault.
 */
class BackupManager
{
    private array $config;

    public function __construct(?array $config = null)
    {
        $this->config = $config ?? Config::load();
    }

    /**
     * Membangun daftar driver cloud yang aktif sesuai pengaturan pengguna.
     * @return array<string, StorageInterface>
     */
    public function getEnabledStorages(): array
    {
        $storages = [];
        $dest = $this->config['destinations'] ?? [];

        if (!empty($dest['gdrive']['enabled'])) {
            $storages['gdrive'] = new GoogleDriveStorage($dest['gdrive']);
        }
        if (!empty($dest['r2']['enabled'])) {
            $storages['r2'] = new CloudflareR2Storage($dest['r2']);
        }
        if (!empty($dest['mega']['enabled'])) {
            $storages['mega'] = new MegaStorage($dest['mega']);
        }

        return $storages;
    }

    /**
     * Mengambil satu driver cloud berdasarkan kode (gdrive, r2, mega).
     */
    public function getStorageByCode(string $code): StorageInterface
    {
        $dest = $this->config['destinations'] ?? [];
        return match ($code) {
            'gdrive' => new GoogleDriveStorage($dest['gdrive'] ?? []),
            'r2' => new CloudflareR2Storage($dest['r2'] ?? []),
            'mega' => new MegaStorage($dest['mega'] ?? []),
            default => throw new RuntimeException('Penyimpanan cloud tidak dikenali: ' . $code),
        };
    }

    /**
     * Menjalankan proses backup penuh (File + Database + Enkripsi Opsional + Multi-Cloud + Retensi).
     */
    public function runBackup(string $trigger = 'manual'): array
    {
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');

        $storages = $this->getEnabledStorages();
        if (empty($storages)) {
            throw new RuntimeException('Belum ada tujuan cloud yang diaktifkan. Aktifkan minimal satu tujuan (Google Drive, Cloudflare R2, atau MEGA).');
        }

        $target = $this->config['target'] ?? [];
        $includeFiles = !empty($target['include_files']);
        $includeDb = !empty($target['include_database']);
        if (!$includeFiles && !$includeDb) {
            throw new RuntimeException('Pilih minimal satu komponen untuk dicadangkan (File Website atau Database).');
        }

        $siteSlug = preg_replace('/[^a-z0-9\-]+/i', '-', strtolower((string)($this->config['site_name'] ?? 'website')));
        $siteSlug = trim((string)$siteSlug, '-') ?: 'website';
        $timestamp = date('Ymd-His');
        $baseName = "backup-{$siteSlug}-{$timestamp}";

        $sqlTemp = null;
        $zipTemp = SAFEVAULT_TEMP_DIR . "/{$baseName}.zip";
        $finalLocalPath = $zipTemp;
        $finalRemoteName = "{$baseName}.zip";
        $dbSummary = null;

        Logger::info('Memulai proses backup.', ['trigger' => $trigger, 'files' => $includeFiles, 'database' => $includeDb]);

        try {
            // 1. Dump Database jika diaktifkan
            if ($includeDb) {
                $sqlTemp = SAFEVAULT_TEMP_DIR . "/{$baseName}.sql";
                $dbEngine = new DatabaseEngine($this->config['database'] ?? []);
                $dbSummary = $dbEngine->dumpToFile($sqlTemp);
            }

            // 2. Arsipkan File + Database + Manifest
            $manifest = [
                'app' => 'SafeVault AutoBackup',
                'version' => SAFEVAULT_VERSION,
                'site_name' => $this->config['site_name'] ?? 'Website',
                'created_at' => date('c'),
                'trigger' => $trigger,
                'includes_files' => $includeFiles,
                'includes_database' => $includeDb,
                'database_summary' => $dbSummary,
                'encrypted' => !empty($this->config['encryption']['enabled']),
            ];

            $archiveStats = FileArchiver::createArchive(
                $zipTemp,
                (string)($target['root_path'] ?? dirname(SAFEVAULT_ROOT)),
                $includeFiles,
                (array)($target['exclude_patterns'] ?? []),
                $sqlTemp,
                $manifest
            );

            // 3. Enkripsi opsional AES-256-GCM
            if (!empty($this->config['encryption']['enabled'])) {
                $pass = (string)($this->config['encryption']['passphrase'] ?? '');
                if ($pass === '') {
                    throw new RuntimeException('Enkripsi aktif tetapi kata sandi enkripsi belum diisi.');
                }
                $encTemp = SAFEVAULT_TEMP_DIR . "/{$baseName}.zip.svenc";
                Crypto::encryptFile($zipTemp, $encTemp, $pass);
                @unlink($zipTemp);
                $finalLocalPath = $encTemp;
                $finalRemoteName = "{$baseName}.zip.svenc";
            }

            // 4. Unggah ke semua tujuan cloud yang aktif
            $results = [];
            $successCount = 0;
            $retention = max(1, (int)($this->config['schedule']['retention_count'] ?? 7));

            foreach ($storages as $code => $driver) {
                try {
                    $uploaded = $driver->upload($finalLocalPath, $finalRemoteName);
                    $pruned = $this->applyRetention($driver, $retention);
                    $results[$code] = [
                        'ok' => true,
                        'provider' => $driver->getName(),
                        'file' => $uploaded['name'],
                        'size' => $uploaded['size'],
                        'pruned' => $pruned,
                    ];
                    $successCount++;
                } catch (\Throwable $e) {
                    $results[$code] = [
                        'ok' => false,
                        'provider' => $driver->getName(),
                        'error' => $e->getMessage(),
                    ];
                    Logger::error('Gagal mengunggah ke ' . $driver->getName(), ['error' => $e->getMessage()]);
                }
            }

            // 5. Simpan status jadwal terbaru
            $this->config['schedule']['last_run_at'] = date('Y-m-d H:i:s');
            $this->config['schedule']['last_status'] = $successCount > 0 ? 'success' : 'failed';
            Config::save($this->config);

            $summaryText = "File: {$finalRemoteName} (" . safevault_format_bytes((int)filesize($finalLocalPath)) . ")\n"
                . "Berhasil terkirim ke {$successCount} dari " . count($storages) . " tujuan cloud.";

            if ($successCount > 0) {
                Logger::success('Backup selesai dengan sukses.', ['file' => $finalRemoteName, 'results' => $results]);
                Notifier::send($this->config, 'Backup Website Berhasil', $summaryText, true);
            } else {
                Logger::error('Semua tujuan unggah cloud gagal.', ['results' => $results]);
                Notifier::send($this->config, 'Backup Website Gagal', $summaryText, false);
            }

            return [
                'ok' => $successCount > 0,
                'filename' => $finalRemoteName,
                'size' => (int)filesize($finalLocalPath),
                'size_human' => safevault_format_bytes((int)filesize($finalLocalPath)),
                'file_count' => $archiveStats['file_count'],
                'db_tables' => $dbSummary['tables'] ?? 0,
                'uploads' => $results,
            ];
        } finally {
            if ($sqlTemp && is_file($sqlTemp)) {
                @unlink($sqlTemp);
            }
            if (is_file($zipTemp)) {
                @unlink($zipTemp);
            }
            if (is_file($finalLocalPath)) {
                @unlink($finalLocalPath);
            }
        }
    }

    /**
     * Mengambil daftar riwayat backup gabungan dari semua cloud yang aktif.
     */
    public function listAllBackups(): array
    {
        $items = [];
        $errors = [];
        foreach ($this->getEnabledStorages() as $code => $driver) {
            try {
                $list = $driver->listBackups();
                foreach ($list as $row) {
                    $row['provider_name'] = $driver->getName();
                    $row['size_human'] = safevault_format_bytes((int)($row['size'] ?? 0));
                    $row['encrypted'] = str_ends_with((string)($row['name'] ?? ''), '.svenc');
                    $items[] = $row;
                }
            } catch (\Throwable $e) {
                $errors[$code] = $e->getMessage();
            }
        }

        usort($items, static fn(array $a, array $b): int => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
        return ['items' => $items, 'errors' => $errors];
    }

    /**
     * Pemulihan 1-Klik yang aman (termasuk Snapshot Pengaman lokal sebelum menimpa data).
     */
    public function restoreBackup(
        string $providerCode,
        string $remoteId,
        string $remoteName,
        bool $restoreFiles = true,
        bool $restoreDatabase = true,
        ?string $passphrase = null,
        bool $createSafetySnapshot = true
    ): array {
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');

        $driver = $this->getStorageByCode($providerCode);
        $downloadedPath = SAFEVAULT_TEMP_DIR . '/restore-' . time() . '-' . basename($remoteName);
        $workingZip = $downloadedPath;
        $sqlTemp = SAFEVAULT_TEMP_DIR . '/restore-' . time() . '.sql';
        $safetyPath = null;

        Logger::info('Memulai proses pemulihan website.', [
            'provider' => $providerCode,
            'file' => $remoteName,
            'restore_files' => $restoreFiles,
            'restore_db' => $restoreDatabase,
        ]);

        try {
            // 1. Unduh arsip dari cloud
            $driver->download($remoteId, $downloadedPath);
            if (!is_file($downloadedPath) || filesize($downloadedPath) === 0) {
                throw new RuntimeException('File backup yang diunduh kosong atau rusak.');
            }

            // 2. Dekripsi jika arsip terenkripsi (.svenc)
            if (str_ends_with($remoteName, '.svenc')) {
                $secret = $passphrase !== null && $passphrase !== ''
                    ? $passphrase
                    : (string)($this->config['encryption']['passphrase'] ?? '');
                if ($secret === '') {
                    throw new RuntimeException('Arsip ini terenkripsi. Masukkan kata sandi enkripsi untuk memulihkan.');
                }
                $workingZip = SAFEVAULT_TEMP_DIR . '/restore-decrypted-' . time() . '.zip';
                Crypto::decryptFile($downloadedPath, $workingZip, $secret);
            }

            // 3. Buat snapshot pengaman lokal sebelum menimpa (opsional, aktif secara default)
            if ($createSafetySnapshot && $restoreDatabase && !empty($this->config['database']['name'])) {
                try {
                    $safetyPath = SAFEVAULT_TEMP_DIR . '/safety-pre-restore-' . date('Ymd-His') . '.sql';
                    $dbEngine = new DatabaseEngine($this->config['database']);
                    $dbEngine->dumpToFile($safetyPath);
                } catch (\Throwable $e) {
                    Logger::warning('Snapshot pengaman database dilewati karena database saat ini tidak dapat dibaca.', ['error' => $e->getMessage()]);
                }
            }

            // 4. Ekstrak file & SQL
            $targetRoot = (string)($this->config['target']['root_path'] ?? dirname(SAFEVAULT_ROOT));
            $extracted = FileArchiver::extractFiles(
                $workingZip,
                $targetRoot,
                $restoreFiles,
                $restoreDatabase ? $sqlTemp : null
            );

            // 5. Pulihkan database jika dipilih dan dump tersedia
            $queriesExecuted = 0;
            if ($restoreDatabase && $extracted['has_sql']) {
                $dbEngine = new DatabaseEngine($this->config['database'] ?? []);
                $queriesExecuted = $dbEngine->restoreFromFile($sqlTemp);
            }

            Logger::success('Pemulihan website berhasil diselesaikan.', [
                'file' => $remoteName,
                'restored_files' => $extracted['restored_files'],
                'sql_queries' => $queriesExecuted,
            ]);

            Notifier::send(
                $this->config,
                'Pemulihan Website Berhasil',
                "Website dipulihkan dari {$remoteName} ({$driver->getName()}).\nFile dipulihkan: {$extracted['restored_files']}\nQuery database dijalankan: {$queriesExecuted}",
                true
            );

            return [
                'ok' => true,
                'restored_files' => $extracted['restored_files'],
                'sql_queries' => $queriesExecuted,
                'safety_snapshot' => $safetyPath ? basename($safetyPath) : null,
            ];
        } finally {
            if (is_file($downloadedPath)) {
                @unlink($downloadedPath);
            }
            if ($workingZip !== $downloadedPath && is_file($workingZip)) {
                @unlink($workingZip);
            }
            if (is_file($sqlTemp)) {
                @unlink($sqlTemp);
            }
        }
    }

    private function applyRetention(StorageInterface $driver, int $keepCount): int
    {
        $deleted = 0;
        try {
            $all = $driver->listBackups();
            if (count($all) <= $keepCount) {
                return 0;
            }
            $toDelete = array_slice($all, $keepCount);
            foreach ($toDelete as $old) {
                $driver->delete((string)$old['id']);
                $deleted++;
            }
        } catch (\Throwable $e) {
            Logger::warning('Pembersihan retensi otomatis sebagian dilewati.', ['error' => $e->getMessage()]);
        }
        return $deleted;
    }
}
