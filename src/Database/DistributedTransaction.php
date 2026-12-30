<?php

declare(strict_types=1);

namespace Jtech\Database;

use Throwable;
use RuntimeException;

class DistributedTransaction
{
    /** @var array<string, Connection> Daftar koneksi yang terlibat */
    private array $connections = [];

    /** @var array<string, string> Mapping nama koneksi => XID (Global Transaction ID) */
    private array $xaIds = [];

    /**
     * Daftarkan koneksi yang akan ikut dalam transaksi terdistribusi.
     *
     * @param string[] $connectionNames Contoh: ['server_order', 'server_wallet']
     */
    public function __construct(array $connectionNames)
    {
        if (count($connectionNames) < 2) {
            throw new RuntimeException("Distributed transaction minimal membutuhkan 2 koneksi.");
        }

        foreach ($connectionNames as $name) {
            $this->connections[$name] = Connection::get($name);
        }
    }

    /**
     * Menjalankan transaksi lintas server menggunakan Two-Phase Commit (2PC / XA).
     *
     * @param callable $callback Menerima array asosiatif [$connName => Connection]
     */
    public function run(callable $callback): mixed
    {
        $baseXid = 'jtech_' . bin2hex(random_bytes(8));
        $started = [];
        $prepared = [];

        try {
            // 1. PHASE 1A: Mulai XA Transaction di semua server
            foreach ($this->connections as $name => $conn) {
                $xid = "{$baseXid}_{$name}";
                $this->xaIds[$name] = $xid;
                $this->xaStart($conn, $xid);
                $started[] = $name;
            }

            // 2. Eksekusi bisnis logic (query di masing-masing server)
            $result = $callback($this->connections);

            // 3. PHASE 1B: End & Prepare (Voting) di semua server
            foreach ($this->connections as $name => $conn) {
                $this->xaPrepare($conn, $this->xaIds[$name]);
                $prepared[] = $name;
            }
        } catch (Throwable $e) {
            // Jika gagal di tengah jalan atau saat Prepare -> Rollback semua yang sudah start/prepare
            foreach ($started as $name) {
                $conn = $this->connections[$name];
                $xid = $this->xaIds[$name];
                $isPrepared = in_array($name, $prepared, true);

                try {
                    $this->xaRollback($conn, $xid, $isPrepared);
                } catch (Throwable $rollbackErr) {
                    // Catat ke log error sistem untuk investigasi manual (XA RECOVER)
                    error_log("Gagal XA ROLLBACK pada [{$name}] XID [{$xid}]: " . $rollbackErr->getMessage());
                }
            }

            throw $e;
        }

        // 4. PHASE 2: Commit Final di semua server
        $commitErrors = [];
        foreach ($this->connections as $name => $conn) {
            try {
                $this->xaCommit($conn, $this->xaIds[$name]);
            } catch (Throwable $commitErr) {
                // PENTING: Karena semua sudah PREPARE, transaksi ini tetap tersimpan di log server.
                // Admin/Worker bisa menjalankan XA COMMIT ulang lewat cron/recovery script.
                $commitErrors[] = "Server [{$name}] XID [{$this->xaIds[$name]}]: " . $commitErr->getMessage();
            }
        }

        if (!empty($commitErrors)) {
            throw new RuntimeException(
                "Sebagian server gagal saat fase COMMIT 2PC (membutuhkan XA RECOVER): " . implode(' | ', $commitErrors)
            );
        }

        return $result;
    }

    private function xaStart(Connection $conn, string $xid): void
    {
        $driver = $conn->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);

        match ($driver) {
            'mysql', 'mariadb' => $conn->getPdo()->exec("XA START '{$xid}'"),
            'pgsql'            => $conn->getPdo()->exec("BEGIN"),
            default            => throw new RuntimeException("Driver '{$driver}' tidak mendukung XA/2PC."),
        };
    }

    private function xaPrepare(Connection $conn, string $xid): void
    {
        $driver = $conn->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);

        match ($driver) {
            'mysql', 'mariadb' => (function () use ($conn, $xid) {
                $conn->getPdo()->exec("XA END '{$xid}'");
                $conn->getPdo()->exec("XA PREPARE '{$xid}'");
            })(),
            'pgsql' => $conn->getPdo()->exec("PREPARE TRANSACTION '{$xid}'"),
            default => throw new RuntimeException("Driver '{$driver}' tidak mendukung XA/2PC."),
        };
    }

    private function xaCommit(Connection $conn, string $xid): void
    {
        $driver = $conn->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);

        match ($driver) {
            'mysql', 'mariadb' => $conn->getPdo()->exec("XA COMMIT '{$xid}'"),
            'pgsql'            => $conn->getPdo()->exec("COMMIT PREPARED '{$xid}'"),
            default            => throw new RuntimeException("Driver '{$driver}' tidak mendukung XA/2PC."),
        };
    }

    private function xaRollback(Connection $conn, string $xid, bool $isPrepared): void
    {
        $driver = $conn->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);

        if ($driver === 'mysql' || $driver === 'mariadb') {
            if (!$isPrepared) {
                $conn->getPdo()->exec("XA END '{$xid}'");
            }
            $conn->getPdo()->exec("XA ROLLBACK '{$xid}'");
            return;
        }

        if ($driver === 'pgsql') {
            $sql = $isPrepared ? "ROLLBACK PREPARED '{$xid}'" : "ROLLBACK";
            $conn->getPdo()->exec($sql);
        }
    }
}
