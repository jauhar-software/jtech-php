<?php

declare(strict_types=1);

namespace Jtech\Database;

use Closure;
use InvalidArgumentException;

abstract class Factory
{
    /** @var class-string<Model> Class Model target */
    protected string $model;

    /** @var int Jumlah record yang akan dibuat */
    protected int $count = 1;

    /** @var array<int, array<string, mixed>|Closure> Daftar override state */
    protected array $states = [];

    /**
     * Definisi default atribut dummy (wajib diimplementasikan di subclass Factory).
     *
     * @return array<string, mixed>
     */
    abstract public function definition(): array;

    public static function new(): static
    {
        return new static();
    }

    /**
     * Menentukan jumlah data dummy yang akan dibuat.
     */
    public function count(int $count): static
    {
        if ($count < 1) {
            throw new InvalidArgumentException('Jumlah count factory minimal 1.');
        }

        $clone = clone $this;
        $clone->count = $count;
        return $clone;
    }

    /**
     * Menimpa sebagian atribut dengan array atau closure(int $index).
     */
    public function state(array|Closure $state): static
    {
        $clone = clone $this;
        $clone->states[] = $state;
        return $clone;
    }

    /**
     * Membuat instance Model tanpa menyimpan ke database.
     *
     * @return Model|Model[]
     */
    public function make(array $overrides = []): Model|array
    {
        $results = [];

        for ($i = 0; $i < $this->count; $i++) {
            $attributes = $this->resolveAttributes($i, $overrides);
            $results[] = new $this->model($attributes);
        }

        return $this->count === 1 ? $results[0] : $results;
    }

    /**
     * Membuat sekaligus menyimpan data dummy ke database.
     *
     * @return Model|Model[]
     */
    public function create(array $overrides = []): Model|array
    {
        $results = [];

        for ($i = 0; $i < $this->count; $i++) {
            $attributes = $this->resolveAttributes($i, $overrides);
            /** @var Model $model */
            $model = $this->model::create($attributes);
            $results[] = $model;
        }

        return $this->count === 1 ? $results[0] : $results;
    }

    private function resolveAttributes(int $index, array $overrides): array
    {
        $attributes = $this->definition();

        foreach ($this->states as $state) {
            $stateData = $state instanceof Closure ? $state($index) : $state;
            $attributes = array_merge($attributes, $stateData);
        }

        return array_merge($attributes, $overrides);
    }

    // ---------------------------------------------------------
    // Built-in Lightweight Fake Data Helpers (Zero Dependency)
    // ---------------------------------------------------------

    protected function fakeName(): string
    {
        $first = ['Budi', 'Siti', 'Andi', 'Rina', 'Jauhar', 'Dimas', 'Putri', 'Agus', 'Dewi', 'Fajar', 'Rizky', 'Nadia'];
        $last  = ['Santoso', 'Wijaya', 'Pratama', 'Saputra', 'Utami', 'Hidayat', 'Nugroho', 'Lestari', 'Kusuma', 'Ramadhan'];

        return $first[array_rand($first)] . ' ' . $last[array_rand($last)];
    }

    protected function fakeEmail(?string $domain = 'example.com'): string
    {
        $prefix = 'user_' . bin2hex(random_bytes(4));
        return "{$prefix}@{$domain}";
    }

    protected function fakePhone(): string
    {
        return '08' . rand(11, 99) . rand(1000, 9999) . rand(1000, 9999);
    }

    protected function fakeNumber(int $min = 1, int $max = 1000): int
    {
        return rand($min, $max);
    }

    protected function fakePick(array $items): mixed
    {
        return $items[array_rand($items)];
    }

    protected function fakeBool(int $chanceTruePercent = 50): bool
    {
        return rand(1, 100) <= $chanceTruePercent;
    }

    protected function fakeSentence(int $words = 6): string
    {
        $pool = ['lorem', 'ipsum', 'dolor', 'sit', 'amet', 'consectetur', 'adipiscing', 'elit', 'sed', 'do', 'eiusmod', 'tempor', 'jtech', 'api', 'server', 'cepat', 'aman'];
        $picked = [];
        for ($i = 0; $i < $words; $i++) {
            $picked[] = $pool[array_rand($pool)];
        }
        return ucfirst(implode(' ', $picked)) . '.';
    }

    protected function fakeUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
