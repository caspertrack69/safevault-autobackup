<?php
declare(strict_types=1);

namespace SafeVault;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use ZipArchive;

/**
 * Pengarsip File Website (Source Code & Konten) menggunakan Pure-PHP ZipArchive.
 * Dilengkapi perlindungan path-traversal saat ekstraksi pemulihan.
 */
class FileArchiver
{
    /**
     * Membuat arsip ZIP berisi folder website, dump SQL (jika ada), dan manifest.json.
     */
    public static function createArchive(
        string $zipPath,
        string $rootPath,
        bool $includeFiles,
        array $excludePatterns,
        ?string $sqlFilePath,
        array $manifest
    ): array {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('Ekstensi PHP ZipArchive tidak aktif di server ini.');
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Gagal membuat file arsip ZIP sementara.');
        }

        $fileCount = 0;
        $realRoot = realpath($rootPath);
        $realSafeVault = realpath(SAFEVAULT_ROOT);

        try {
            if ($includeFiles) {
                if ($realRoot === false || !is_dir($realRoot)) {
                    throw new RuntimeException('Folder website tidak ditemukan: ' . $rootPath);
                }

                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($realRoot, RecursiveDirectoryIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::SELF_FIRST
                );

                foreach ($iterator as $item) {
                    $fullPath = $item->getRealPath();
                    if ($fullPath === false) {
                        continue;
                    }
                    // Jangan pernah membackup folder SafeVault sendiri agar tidak rekursif
                    if ($realSafeVault !== false && str_starts_with($fullPath, $realSafeVault)) {
                        continue;
                    }

                    $relPath = ltrim(str_replace('\\', '/', substr($fullPath, strlen($realRoot))), '/');
                    if ($relPath === '' || self::isExcluded($relPath, $excludePatterns)) {
                        continue;
                    }

                    if ($item->isDir()) {
                        $zip->addEmptyDir('files/' . $relPath);
                    } elseif ($item->isFile() && is_readable($fullPath)) {
                        $zip->addFile($fullPath, 'files/' . $relPath);
                        $fileCount++;
                    }
                }
            }

            if ($sqlFilePath !== null && is_file($sqlFilePath)) {
                $zip->addFile($sqlFilePath, 'database/dump.sql');
            }

            $manifest['file_count'] = $fileCount;
            $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } finally {
            $zip->close();
        }

        return [
            'file_count' => $fileCount,
            'archive_size' => (int)filesize($zipPath),
        ];
    }

    /**
     * Mengekstrak file dari arsip backup ke folder target secara aman.
     */
    public static function extractFiles(string $zipPath, string $targetRoot, bool $restoreFiles, ?string $extractSqlTo = null): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('Ekstensi PHP ZipArchive tidak aktif di server ini.');
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Gagal membuka file arsip backup ZIP.');
        }

        $manifestRaw = $zip->getFromName('manifest.json');
        $manifest = is_string($manifestRaw) ? (json_decode($manifestRaw, true) ?: []) : [];
        $restoredCount = 0;
        $hasSql = false;
        $realTarget = rtrim(str_replace('\\', '/', $targetRoot), '/');

        try {
            if ($extractSqlTo !== null && $zip->locateName('database/dump.sql') !== false) {
                $sqlStream = $zip->getStream('database/dump.sql');
                if ($sqlStream) {
                    $out = fopen($extractSqlTo, 'wb');
                    if ($out) {
                        stream_copy_to_stream($sqlStream, $out);
                        fclose($out);
                        $hasSql = true;
                    }
                    fclose($sqlStream);
                }
            }

            if ($restoreFiles) {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entryName = (string)$zip->getNameIndex($i);
                    if (!str_starts_with($entryName, 'files/')) {
                        continue;
                    }
                    $rel = substr($entryName, 6);
                    if ($rel === '' || str_contains($rel, '..') || str_starts_with($rel, '/')) {
                        continue;
                    }

                    $dest = $realTarget . '/' . $rel;
                    if (str_ends_with($entryName, '/')) {
                        if (!is_dir($dest)) {
                            @mkdir($dest, 0755, true);
                        }
                        continue;
                    }

                    $parentDir = dirname($dest);
                    if (!is_dir($parentDir)) {
                        @mkdir($parentDir, 0755, true);
                    }

                    $stream = $zip->getStream($entryName);
                    if ($stream) {
                        $out = fopen($dest, 'wb');
                        if ($out) {
                            stream_copy_to_stream($stream, $out);
                            fclose($out);
                            $restoredCount++;
                        }
                        fclose($stream);
                    }
                }
            }
        } finally {
            $zip->close();
        }

        return [
            'manifest' => $manifest,
            'restored_files' => $restoredCount,
            'has_sql' => $hasSql,
        ];
    }

    private static function isExcluded(string $relPath, array $patterns): bool
    {
        $segments = explode('/', $relPath);
        foreach ($patterns as $rawPattern) {
            $pattern = trim((string)$rawPattern);
            if ($pattern === '') {
                continue;
            }
            if (str_starts_with($pattern, '*.')) {
                $ext = substr($pattern, 1);
                if (str_ends_with(strtolower($relPath), strtolower($ext))) {
                    return true;
                }
                continue;
            }
            foreach ($segments as $seg) {
                if (strcasecmp($seg, $pattern) === 0) {
                    return true;
                }
            }
            if (str_starts_with($relPath, $pattern . '/') || $relPath === $pattern) {
                return true;
            }
        }
        return false;
    }
}
