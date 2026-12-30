<?php

declare(strict_types=1);

namespace Jtech\Database;

use PDO;

class Schema
{
    private static ?string $connectionName = null;

    /**
     * Memilih koneksi database tertentu (chainable).
     * Contoh: Schema::connection('auth')->create('users', function (Blueprint $table) { ... });
     */
    public static function connection(?string $name): self
    {
        self::$connectionName = $name;
        return new self();
    }

    public static function create(string $table, callable $callback, ?string $connectionName = null): void
    {
        $conn = Connection::get($connectionName ?? self::$connectionName);
        self::$connectionName = null;

        $driver = (string) $conn->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
        $blueprint = new Blueprint($table, $driver);

        $callback($blueprint);

        $conn->query($blueprint->toCreateSql());
    }

    public static function dropIfExists(string $table, ?string $connectionName = null): void
    {
        $conn = Connection::get($connectionName ?? self::$connectionName);
        self::$connectionName = null;

        $driver = (string) $conn->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
        $quoted = ($driver === 'mysql' || $driver === 'mariadb') ? "`{$table}`" : $table;

        $conn->query("DROP TABLE IF EXISTS {$quoted}");
    }

    public static function hasTable(string $table, ?string $connectionName = null): bool
    {
        $conn = Connection::get($connectionName ?? self::$connectionName);
        self::$connectionName = null;

        $driver = (string) $conn->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME);

        $stmt = match ($driver) {
            'mysql', 'mariadb' => $conn->query("SHOW TABLES LIKE ?", [$table]),
            'sqlite'           => $conn->query("SELECT name FROM sqlite_master WHERE type='table' AND name = ?", [$table]),
            'pgsql'            => $conn->query("SELECT to_regclass(?)", [$table]),
            default            => $conn->query("SELECT 1 FROM {$table} LIMIT 1"),
        };

        return (bool) $stmt->fetchColumn();
    }

    /**
     * Mengubah struktur tabel yang sudah ada (ADD / MODIFY / DROP COLUMN).
     */
    public static function table(string $table, callable $callback, ?string $connectionName = null): void
    {
        $conn = Connection::get($connectionName ?? self::$connectionName);
        self::$connectionName = null;

        $driver = (string) $conn->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
        $blueprint = new Blueprint($table, $driver);

        $callback($blueprint);

        foreach ($blueprint->toAlterSql() as $sql) {
            $conn->query($sql);
        }
    }
}
