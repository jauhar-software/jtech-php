<?php

declare(strict_types=1);

namespace Jtech\Database;

abstract class Seeder
{
    /** @var string|null Koneksi database default untuk seeder ini */
    protected ?string $connection = null;

    /**
     * Jalankan seeder.
     */
    abstract public function run(): void;

    /**
     * Memanggil class Seeder lain dari dalam Seeder (seperti DatabaseSeeder).
     *
     * @param string|string[] $classes
     */
    protected function call(string|array $classes): void
    {
        $classes = is_array($classes) ? $classes : [$classes];

        foreach ($classes as $class) {
            /** @var Seeder $seeder */
            $seeder = new $class();
            echo "  \033[36m→ Seeding:\033[0m {$class}\n";
            $seeder->run();
        }
    }

    protected function getConnection(): Connection
    {
        return Connection::get($this->connection);
    }
}
