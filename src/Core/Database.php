<?php
declare(strict_types=1);

namespace LeadOps\Core;

use PDO;
use PDOException;
use RuntimeException;

final class Database
{
    private PDO $pdo;
    private string $driver;

    public function __construct(PDO $pdo, string $driver)
    {
        $this->pdo = $pdo;
        $this->driver = $driver;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function connect(array $config): self
    {
        $preferred = strtolower((string) ($config['driver'] ?? 'mysql'));
        $allowFallback = (bool) ($config['allow_sqlite_fallback'] ?? false);

        if ($preferred === 'mysql') {
            try {
                $m = $config['mysql'];
                $dsn = sprintf(
                    'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                    (string) $m['host'],
                    (int) $m['port'],
                    (string) $m['database']
                );
                $pdo = new PDO($dsn, (string) $m['username'], (string) $m['password'], [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+00:00'",
                ]);
                return new self($pdo, 'mysql');
            } catch (PDOException $e) {
                if (!$allowFallback) {
                    throw new RuntimeException('Primary MySQL connection failed in production mode.', 0, $e);
                }
            }
        }

        $sqlitePath = (string) ($config['sqlite']['path'] ?? ':memory:');
        if ($sqlitePath !== ':memory:') {
            $dir = dirname($sqlitePath);
            if (!is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
        }

        $pdo = new PDO('sqlite:' . $sqlitePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        if ($sqlitePath !== ':memory:') {
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA synchronous = NORMAL');
            $pdo->exec('PRAGMA temp_store = MEMORY');
            $pdo->exec('PRAGMA cache_size = -16000');
            $pdo->exec('PRAGMA busy_timeout = 5000');
        }
        return new self($pdo, 'sqlite');
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function driver(): string
    {
        return $this->driver;
    }

    public function hasTable(string $table): bool
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            return false;
        }
        try {
            $this->pdo->query("SELECT 1 FROM `{$table}` LIMIT 1");
            return true;
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * @template T
     * @param callable(PDO): T $fn
     * @return T
     */
    public function transaction(callable $fn)
    {
        $started = !$this->pdo->inTransaction();
        if ($started) {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $fn($this->pdo);
            if ($started && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($started && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function migrate(string $migrationsRoot): void
    {
        $dir = rtrim($migrationsRoot, '\\/') . DIRECTORY_SEPARATOR . $this->driver;
        if (!is_dir($dir)) {
            throw new RuntimeException('Missing migrations directory for driver: ' . $this->driver);
        }
        $files = glob($dir . DIRECTORY_SEPARATOR . '*.sql') ?: [];
        sort($files, SORT_STRING);
        if (!$files) {
            return;
        }

        // Ensure schema_migrations exists first via first statement or query
        $applied = [];
        try {
            $rows = $this->pdo->query('SELECT version FROM `schema_migrations`')->fetchAll(PDO::FETCH_COLUMN);
            if (is_array($rows)) {
                $applied = array_flip(array_map('strval', $rows));
            }
        } catch (PDOException $e) {
            $applied = [];
        }

        foreach ($files as $file) {
            $version = basename($file, '.sql');
            if (isset($applied[$version])) {
                continue;
            }
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new RuntimeException('Unable to read migration: ' . $file);
            }
            $statements = $this->splitSqlStatements($sql);
            foreach ($statements as $statement) {
                $this->pdo->exec($statement);
            }
            $stmt = $this->pdo->prepare('INSERT INTO `schema_migrations` (`version`, `applied_at`) VALUES (?, ?)');
            $stmt->execute([$version, Clock::utcNow()]);
        }
    }

    /**
     * @return list<string>
     */
    private function splitSqlStatements(string $sql): array
    {
        $lines = preg_split('/\R/', $sql) ?: [];
        $clean = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                continue;
            }
            $clean[] = $line;
        }
        $chunks = explode(';', implode("\n", $clean));
        $out = [];
        foreach ($chunks as $chunk) {
            $stmt = trim($chunk);
            if ($stmt !== '') {
                $out[] = $stmt;
            }
        }
        return $out;
    }
}
