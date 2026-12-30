<?php

declare(strict_types=1);

namespace Jtech\Database;

use PDO;
use PDOException;
use PDOStatement;
use InvalidArgumentException;
use Throwable;

class Connection
{
    /** @var array<string, array> Konfigurasi semua database */
    private static array $configs = [];

    /** @var array<string, self> Pool instance koneksi yang sudah terbuka */
    private static array $instances = [];

    /** @var string Nama koneksi default */
    private static string $defaultConnection = 'default';

    /** @var PDO Instance PDO aktif */
    private PDO $pdo;

    /** @var string Nama konfigurasi koneksi saat ini */
    private string $name;

    /** @var string Nama database aktif saat ini */
    private string $databaseName;

    /** @var int Level kedalaman transaksi untuk nested transaction */
    private int $transactionLevel = 0;

    /**
     * Constructor dibuat private agar diakses melalui static method get()
     */
    private function __construct(string $name, array $config)
    {
        $this->name = $name;
        $this->databaseName = $config['database'] ?? '';
        $this->pdo = $this->createPdo($config);
    }

    /**
     * Mendaftarkan konfigurasi koneksi database (bisa multi-database).
     */
    public static function configure(array $configs, string $default = 'default'): void
    {
        self::$configs = $configs;
        self::$defaultConnection = $default;
    }

    /**
     * Menambahkan satu konfigurasi koneksi secara dinamis.
     */
    public static function addConnection(string $name, array $config): void
    {
        self::$configs[$name] = $config;
    }

    /**
     * Mengambil instance Connection (Lazy Loading & Singleton per nama koneksi).
     */
    public static function get(?string $name = null): self
    {
        $name = $name ?? self::$defaultConnection;

        if (!isset(self::$instances[$name])) {
            if (!isset(self::$configs[$name])) {
                throw new InvalidArgumentException("Konfigurasi database '{$name}' tidak ditemukan.");
            }
            self::$instances[$name] = new self($name, self::$configs[$name]);
        }

        return self::$instances[$name];
    }

    /**
     * Membuat instance PDO sesuai driver yang dipilih.
     */
    private function createPdo(array $config): PDO
    {
        $driver = strtolower($config['driver'] ?? 'mysql');
        $host = $config['host'] ?? '127.0.0.1';
        $port = $config['port'] ?? null;
        $db = $config['database'] ?? '';
        $charset = $config['charset'] ?? 'utf8mb4';
        $username = $config['username'] ?? null;
        $password = $config['password'] ?? null;

        $options = $config['options'] ?? [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        $dsn = match ($driver) {
            'mysql', 'mariadb' => "mysql:host={$host}" . ($port ? ";port={$port}" : "") . ";dbname={$db};charset={$charset}",
            'pgsql'            => "pgsql:host={$host}" . ($port ? ";port={$port}" : "") . ";dbname={$db}",
            'sqlite'           => "sqlite:{$db}",
            'sqlsrv'           => "sqlsrv:Server={$host}" . ($port ? ",{$port}" : "") . ";Database={$db}",
            default            => throw new InvalidArgumentException("Driver '{$driver}' tidak didukung."),
        };

        try {
            return new PDO($dsn, $username, $password, $options);
        } catch (PDOException $e) {
            throw new PDOException("Gagal konek ke database '{$this->name}': " . $e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * Mengambil objek PDO mentah jika dibutuhkan operasi spesifik.
     */
    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * Mengambil nama database dari koneksi ini.
     */
    public function getDatabaseName(): string
    {
        return $this->databaseName;
    }

    /**
     * Helper Cross-Database: Menghasilkan nama tabel lengkap beserta nama databasenya.
     * Contoh: $conn->table('users', 'db_auth') -> "`db_auth`.`users`" (tergantung driver)
     */
    public function crossTable(string $table, ?string $connectionName = null): string
    {
        $dbName = $connectionName !== null
            ? (self::$configs[$connectionName]['database'] ?? $connectionName)
            : $this->databaseName;

        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        return match ($driver) {
            'mysql', 'mariadb' => "`{$dbName}`.`{$table}`",
            'pgsql'            => "\"{$dbName}\".\"public\".\"{$table}\"", // Asumsi schema public
            'sqlsrv'           => "[{$dbName}].[dbo].[{$table}]",
            default            => "{$dbName}.{$table}",
        };
    }

    /**
     * Menjalankan query dengan prepared statement.
     */
    public function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    /**
     * Memulai Transaction (Mendukung Nested Transaction via SAVEPOINT).
     */
    public function beginTransaction(): void
    {
        if ($this->transactionLevel === 0) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec("SAVEPOINT sp_level_{$this->transactionLevel}");
        }

        $this->transactionLevel++;
    }

    /**
     * Commit Transaction.
     */
    public function commit(): void
    {
        if ($this->transactionLevel === 0) {
            return;
        }

        $this->transactionLevel--;

        if ($this->transactionLevel === 0) {
            $this->pdo->commit();
        } else {
            $this->pdo->exec("RELEASE SAVEPOINT sp_level_{$this->transactionLevel}");
        }
    }

    /**
     * Rollback Transaction.
     */
    public function rollBack(): void
    {
        if ($this->transactionLevel === 0) {
            return;
        }

        $this->transactionLevel--;

        if ($this->transactionLevel === 0) {
            $this->pdo->rollBack();
        } else {
            $this->pdo->exec("ROLLBACK TO SAVEPOINT sp_level_{$this->transactionLevel}");
        }
    }

    /**
     * Menjalankan callback di dalam transaction secara otomatis (Auto commit / rollback).
     */
    public function transaction(callable $callback): mixed
    {
        $this->beginTransaction();

        try {
            $result = $callback($this);
            $this->commit();
            return $result;
        } catch (Throwable $e) {
            $this->rollBack();
            throw $e;
        }
    }

    /**
     * Menutup koneksi tertentu atau semua koneksi.
     */
    public static function disconnect(?string $name = null): void
    {
        if ($name === null) {
            self::$instances = [];
        } else {
            unset(self::$instances[$name]);
        }
    }
}
