<?php

declare(strict_types=1);

namespace Jtech\Database;

use RuntimeException;

class Migrator
{
    private Connection $connection;
    private string $migrationsPath;
    private string $table = 'migrations';

    public function __construct(string $migrationsPath, ?string $connectionName = null)
    {
        $this->migrationsPath = rtrim($migrationsPath, '/\\');
        $this->connection = Connection::get($connectionName);
        $this->ensureMigrationsTable();
    }

    private function ensureMigrationsTable(): void
    {
        $driver = (string) $this->connection->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);

        $primaryKey = match ($driver) {
            'sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            'pgsql' => 'SERIAL PRIMARY KEY',
            default => 'INT AUTO_INCREMENT PRIMARY KEY',
        };

        $this->connection->query("
            CREATE TABLE IF NOT EXISTS {$this->table} (
                id {$primaryKey},
                migration VARCHAR(255) NOT NULL UNIQUE,
                batch INT NOT NULL,
                migrated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )
        ");
    }

    /**
     * Menjalankan semua file migrasi yang belum pernah dijalankan.
     *
     * @return string[] Daftar migrasi yang berhasil dijalankan
     */
    public function migrate(): array
    {
        $files = $this->getMigrationFiles();
        $ran = $this->getRanMigrations();
        $pending = array_diff(array_keys($files), $ran);

        if (empty($pending)) {
            return [];
        }

        $batch = $this->getLastBatchNumber() + 1;
        $executed = [];

        foreach ($pending as $name) {
            $migration = $this->resolve($files[$name]);
            $migration->up($migration->getConnection());

            $this->connection->query(
                "INSERT INTO {$this->table} (migration, batch) VALUES (?, ?)",
                [$name, $batch]
            );
            $executed[] = $name;
        }

        return $executed;
    }

    /**
     * Membatalkan batch migrasi terakhir.
     *
     * @return string[] Daftar migrasi yang berhasil di-rollback
     */
    public function rollback(): array
    {
        $lastBatch = $this->getLastBatchNumber();
        if ($lastBatch === 0) {
            return [];
        }

        $rows = $this->connection->query(
            "SELECT migration FROM {$this->table} WHERE batch = ? ORDER BY id DESC",
            [$lastBatch]
        )->fetchAll(\PDO::FETCH_COLUMN);

        $files = $this->getMigrationFiles();
        $rolledBack = [];

        foreach ($rows as $name) {
            if (!isset($files[$name])) {
                continue;
            }

            $migration = $this->resolve($files[$name]);
            $migration->down($migration->getConnection());

            $this->connection->query("DELETE FROM {$this->table} WHERE migration = ?", [$name]);
            $rolledBack[] = $name;
        }

        return $rolledBack;
    }

    private function getMigrationFiles(): array
    {
        if (!is_dir($this->migrationsPath)) {
            throw new RuntimeException("Direktori migrasi tidak ditemukan: {$this->migrationsPath}");
        }

        $files = glob($this->migrationsPath . '/*.php') ?: [];
        sort($files);

        $map = [];
        foreach ($files as $file) {
            $map[pathinfo($file, PATHINFO_FILENAME)] = $file;
        }
        return $map;
    }

    private function getRanMigrations(): array
    {
        return $this->connection
            ->query("SELECT migration FROM {$this->table}")
            ->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function getLastBatchNumber(): int
    {
        $val = $this->connection
            ->query("SELECT MAX(batch) FROM {$this->table}")
            ->fetchColumn();

        return (int) ($val ?? 0);
    }

    private function resolve(string $file): Migration
    {
        $migration = require $file;
        if (!$migration instanceof Migration) {
            throw new RuntimeException("File migrasi '{$file}' harus mengembalikan instance Jtech\\Database\\Migration.");
        }
        return $migration;
    }

    /**
     * Menampilkan status seluruh file migrasi (Sudah dijalankan / Pending).
     *
     * @return array<int, array{migration: string, status: string, batch: int|null}>
     */
    public function status(): array
    {
        $files = $this->getMigrationFiles();
        $rows = $this->connection
            ->query("SELECT migration, batch FROM {$this->table}")
            ->fetchAll(\PDO::FETCH_KEY_PAIR); // ['nama_migrasi' => batch]

        $result = [];
        foreach (array_keys($files) as $name) {
            $isRan = array_key_exists($name, $rows);
            $result[] = [
                'migration' => $name,
                'status'    => $isRan ? 'Ran' : 'Pending',
                'batch'     => $isRan ? (int) $rows[$name] : null,
            ];
        }

        return $result;
    }

    /**
     * Menghapus semua tabel (reset total) lalu menjalankan ulang seluruh migrasi dari awal.
     *
     * @return string[] Daftar migrasi yang dijalankan ulang
     */
    public function fresh(): array
    {
        $driver = (string) $this->connection->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);

        // Nonaktifkan foreign key check sementara saat drop semua tabel
        if ($driver === 'mysql' || $driver === 'mariadb') {
            $this->connection->query('SET FOREIGN_KEY_CHECKS = 0');
            $tables = $this->connection->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
            foreach ($tables as $table) {
                $this->connection->query("DROP TABLE IF EXISTS `{$table}`");
            }
            $this->connection->query('SET FOREIGN_KEY_CHECKS = 1');
        } elseif ($driver === 'sqlite') {
            $tables = $this->connection
                ->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")
                ->fetchAll(\PDO::FETCH_COLUMN);
            foreach ($tables as $table) {
                $this->connection->query("DROP TABLE IF EXISTS \"{$table}\"");
            }
        } elseif ($driver === 'pgsql') {
            $tables = $this->connection
                ->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public'")
                ->fetchAll(\PDO::FETCH_COLUMN);
            foreach ($tables as $table) {
                $this->connection->query("DROP TABLE IF EXISTS \"{$table}\" CASCADE");
            }
        }

        // Buat ulang tabel tracking migrations lalu jalankan semua migrasi
        $this->ensureMigrationsTable();
        return $this->migrate();
    }
}
