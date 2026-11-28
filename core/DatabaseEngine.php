<?php
declare(strict_types=1);

namespace SafeVault;

use PDO;
use RuntimeException;

/**
 * Mesin Backup dan Restore Database Pure-PHP (PDO).
 * Berjalan penuh di Shared Hosting (meskipun mysqldump/exec diblokir) maupun VPS.
 * Mendukung MySQL/MariaDB dan PostgreSQL.
 */
class DatabaseEngine
{
    private array $cfg;

    public function __construct(array $dbConfig)
    {
        $this->cfg = $dbConfig;
    }

    public function connect(): PDO
    {
        $driver = (string)($this->cfg['driver'] ?? 'mysql');
        $host = trim((string)($this->cfg['host'] ?? '127.0.0.1'));
        $port = (int)($this->cfg['port'] ?? ($driver === 'pgsql' ? 5432 : 3306));
        $name = trim((string)($this->cfg['name'] ?? ''));
        $user = trim((string)($this->cfg['user'] ?? ''));
        $pass = (string)($this->cfg['password'] ?? '');
        $charset = (string)($this->cfg['charset'] ?? 'utf8mb4');

        if ($name === '' || $user === '') {
            throw new RuntimeException('Nama database dan user database wajib diisi.');
        }

        if ($driver === 'pgsql') {
            $dsn = "pgsql:host={$host};port={$port};dbname={$name}";
        } else {
            $dsn = "mysql:host={$host};port={$port};dbname={$name};charset={$charset}";
        }

        return new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 15,
        ]);
    }

    public function testConnection(): array
    {
        try {
            $pdo = $this->connect();
            $driver = (string)($this->cfg['driver'] ?? 'mysql');
            $tables = $this->listTables($pdo, $driver);
            return [
                'ok' => true,
                'message' => 'Koneksi database berhasil. Ditemukan ' . count($tables) . ' tabel.',
                'table_count' => count($tables),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'message' => 'Gagal terhubung ke database: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Mengekspor seluruh struktur dan isi database ke file .sql secara bertahap (hemat RAM).
     */
    public function dumpToFile(string $sqlPath): array
    {
        $pdo = $this->connect();
        $driver = (string)($this->cfg['driver'] ?? 'mysql');
        $tables = $this->listTables($pdo, $driver);

        $fh = fopen($sqlPath, 'wb');
        if (!$fh) {
            throw new RuntimeException('Gagal membuat file dump SQL sementara.');
        }

        $totalRows = 0;
        try {
            fwrite($fh, "/* SafeVault AutoBackup SQL Dump */\n");
            fwrite($fh, "/* Waktu: " . date('Y-m-d H:i:s') . " */\n");
            fwrite($fh, "/* Driver: {$driver} */\n\n");

            if ($driver === 'mysql') {
                fwrite($fh, "SET NAMES utf8mb4;\n");
                fwrite($fh, "SET FOREIGN_KEY_CHECKS=0;\n");
                fwrite($fh, "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");
            }

            foreach ($tables as $table) {
                $quotedTable = $driver === 'pgsql' ? '"' . str_replace('"', '""', $table) . '"' : '`' . str_replace('`', '``', $table) . '`';
                fwrite($fh, "/* Struktur tabel {$table} */\n");
                fwrite($fh, "DROP TABLE IF EXISTS {$quotedTable};\n");

                if ($driver === 'mysql') {
                    $stmt = $pdo->query("SHOW CREATE TABLE {$quotedTable}");
                    $row = $stmt ? $stmt->fetch(PDO::FETCH_NUM) : false;
                    if ($row && isset($row[1])) {
                        fwrite($fh, $row[1] . ";\n\n");
                    }
                } else {
                    $createSql = $this->buildPostgresCreateTable($pdo, $table);
                    fwrite($fh, $createSql . "\n\n");
                }

                // Ekspor data dalam batch 250 baris
                $dataStmt = $pdo->query("SELECT * FROM {$quotedTable}");
                if (!$dataStmt) {
                    continue;
                }

                $batch = [];
                $colNames = null;
                while ($record = $dataStmt->fetch(PDO::FETCH_ASSOC)) {
                    if ($colNames === null) {
                        $cols = array_keys($record);
                        $colNames = implode(', ', array_map(
                            static fn(string $c): string => $driver === 'pgsql'
                                ? '"' . str_replace('"', '""', $c) . '"'
                                : '`' . str_replace('`', '``', $c) . '`',
                            $cols
                        ));
                    }
                    $vals = [];
                    foreach ($record as $val) {
                        if ($val === null) {
                            $vals[] = 'NULL';
                        } else {
                            $vals[] = $pdo->quote((string)$val);
                        }
                    }
                    $batch[] = '(' . implode(', ', $vals) . ')';
                    $totalRows++;

                    if (count($batch) >= 250) {
                        fwrite($fh, "INSERT INTO {$quotedTable} ({$colNames}) VALUES\n" . implode(",\n", $batch) . ";\n");
                        $batch = [];
                    }
                }

                if (!empty($batch)) {
                    fwrite($fh, "INSERT INTO {$quotedTable} ({$colNames}) VALUES\n" . implode(",\n", $batch) . ";\n");
                }
                fwrite($fh, "\n");
            }

            if ($driver === 'mysql') {
                fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
            }
        } finally {
            fclose($fh);
        }

        return [
            'tables' => count($tables),
            'rows' => $totalRows,
            'size' => (int)filesize($sqlPath),
        ];
    }

    /**
     * Memulihkan database dari file .sql secara aman statement demi statement.
     */
    public function restoreFromFile(string $sqlPath): int
    {
        if (!is_file($sqlPath)) {
            throw new RuntimeException('File SQL pemulihan tidak ditemukan di dalam arsip backup.');
        }

        $pdo = $this->connect();
        $driver = (string)($this->cfg['driver'] ?? 'mysql');
        if ($driver === 'mysql') {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        }

        $fh = fopen($sqlPath, 'rb');
        if (!$fh) {
            throw new RuntimeException('Gagal membuka file SQL pemulihan.');
        }

        $executed = 0;
        $buffer = '';
        $inString = false;
        $stringChar = '';

        try {
            while (($line = fgets($fh)) !== false) {
                $trimmed = trim($line);
                if ($buffer === '' && ($trimmed === '' || str_starts_with($trimmed, '/*'))) {
                    continue;
                }

                $len = strlen($line);
                for ($i = 0; $i < $len; $i++) {
                    $ch = $line[$i];
                    $prev = $i > 0 ? $line[$i - 1] : '';
                    if ($inString) {
                        if ($ch === $stringChar && $prev !== '\\') {
                            $inString = false;
                        }
                    } elseif ($ch === '\'' || $ch === '"') {
                        $inString = true;
                        $stringChar = $ch;
                    }
                    $buffer .= $ch;
                    if (!$inString && $ch === ';') {
                        $sql = trim($buffer);
                        $buffer = '';
                        if ($sql !== '' && $sql !== ';') {
                            $pdo->exec($sql);
                            $executed++;
                        }
                    }
                }
            }

            $remaining = trim($buffer);
            if ($remaining !== '' && $remaining !== ';') {
                $pdo->exec($remaining);
                $executed++;
            }
        } finally {
            fclose($fh);
            if ($driver === 'mysql') {
                $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
            }
        }

        return $executed;
    }

    /**
     * Deteksi otomatis kredensial database dari WordPress (wp-config.php) atau Laravel (.env).
     */
    public static function autoDetectFromPath(string $rootPath): array
    {
        $rootPath = rtrim($rootPath, '/\\');

        // Cek WordPress wp-config.php
        $wpConfig = $rootPath . '/wp-config.php';
        if (is_file($wpConfig) && is_readable($wpConfig)) {
            $content = (string)file_get_contents($wpConfig);
            $extract = static function (string $key) use ($content): string {
                if (preg_match("/define\(\s*['\"]" . preg_quote($key, '/') . "['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/", $content, $m)) {
                    return $m[1];
                }
                return '';
            };
            $dbHostRaw = $extract('DB_HOST');
            $host = $dbHostRaw !== '' ? $dbHostRaw : '127.0.0.1';
            $port = 3306;
            if (str_contains($host, ':')) {
                [$h, $p] = explode(':', $host, 2);
                $host = $h;
                if (is_numeric($p)) {
                    $port = (int)$p;
                }
            }
            return [
                'detected' => true,
                'preset' => 'wordpress',
                'source' => 'wp-config.php',
                'database' => [
                    'driver' => 'mysql',
                    'host' => $host,
                    'port' => $port,
                    'name' => $extract('DB_NAME'),
                    'user' => $extract('DB_USER'),
                    'password' => $extract('DB_PASSWORD'),
                ],
            ];
        }

        // Cek Laravel / PHP .env
        $envFile = $rootPath . '/.env';
        if (is_file($envFile) && is_readable($envFile)) {
            $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $env = [];
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $env[trim($k)] = trim(trim($v), "\"'");
            }
            if (!empty($env['DB_DATABASE'])) {
                $driver = ($env['DB_CONNECTION'] ?? 'mysql') === 'pgsql' ? 'pgsql' : 'mysql';
                return [
                    'detected' => true,
                    'preset' => 'laravel',
                    'source' => '.env',
                    'database' => [
                        'driver' => $driver,
                        'host' => $env['DB_HOST'] ?? '127.0.0.1',
                        'port' => (int)($env['DB_PORT'] ?? ($driver === 'pgsql' ? 5432 : 3306)),
                        'name' => $env['DB_DATABASE'] ?? '',
                        'user' => $env['DB_USERNAME'] ?? '',
                        'password' => $env['DB_PASSWORD'] ?? '',
                    ],
                ];
            }
        }

        return [
            'detected' => false,
            'message' => 'Tidak ditemukan file wp-config.php atau .env di folder tersebut. Anda dapat mengisi data database secara manual.',
        ];
    }

    private function listTables(PDO $pdo, string $driver): array
    {
        if ($driver === 'pgsql') {
            $stmt = $pdo->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename");
            return $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
        }
        $stmt = $pdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"');
        return $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN, 0) : [];
    }

    private function buildPostgresCreateTable(PDO $pdo, string $table): string
    {
        $stmt = $pdo->prepare("SELECT column_name, data_type, is_nullable, column_default FROM information_schema.columns WHERE table_schema = 'public' AND table_name = :t ORDER BY ordinal_position");
        $stmt->execute([':t' => $table]);
        $cols = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $defs = [];
        foreach ($cols as $c) {
            $line = '"' . $c['column_name'] . '" ' . $c['data_type'];
            if ($c['is_nullable'] === 'NO') {
                $line .= ' NOT NULL';
            }
            if ($c['column_default'] !== null) {
                $line .= ' DEFAULT ' . $c['column_default'];
            }
            $defs[] = $line;
        }
        return 'CREATE TABLE "' . str_replace('"', '""', $table) . '" (' . implode(', ', $defs) . ');';
    }
}
