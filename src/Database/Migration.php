<?php

declare(strict_types=1);

namespace Jtech\Database;

abstract class Migration
{
    /** @var string|null Koneksi database target migrasi ini */
    protected ?string $connection = null;

    public function getConnection(): Connection
    {
        return Connection::get($this->connection);
    }

    abstract public function up(Connection $conn): void;
    abstract public function down(Connection $conn): void;
}
