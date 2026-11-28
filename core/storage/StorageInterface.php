<?php
declare(strict_types=1);

namespace SafeVault\Storage;

/**
 * Kontrak standar untuk semua tujuan cloud storage (Google Drive, Cloudflare R2, MEGA).
 */
interface StorageInterface
{
    public function getName(): string;

    public function getCode(): string;

    /**
     * Menguji koneksi ke cloud storage.
     * @return array{ok:bool, message:string}
     */
    public function testConnection(): array;

    /**
     * Mengunggah file backup lokal ke cloud storage.
     * @return array{id:string, name:string, size:int}
     */
    public function upload(string $localPath, string $remoteFilename): array;

    /**
     * Mengambil daftar file backup yang tersimpan di cloud.
     * @return array<int, array{id:string, name:string, size:int, created_at:string, provider:string}>
     */
    public function listBackups(): array;

    /**
     * Mengunduh file backup dari cloud ke path lokal sementara.
     */
    public function download(string $remoteIdOrName, string $localDestPath): void;

    /**
     * Menghapus file backup lama dari cloud (untuk kebijakan retensi otomatis).
     */
    public function delete(string $remoteIdOrName): void;
}
