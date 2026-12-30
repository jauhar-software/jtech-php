<?php

declare(strict_types=1);

namespace Jtech\Schedule;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Parser ekspresi cron 5 field: menit jam hari-bulan bulan hari-minggu.
 *
 * Mendukung: `*`, `*\/n`, nilai tunggal, range `a-b`, range/step `a-b/n`,
 * dan daftar `a,c,e`. Hari-minggu: 0 dan 7 sama-sama Minggu.
 * Semantik DOM/DOW mengikuti cron klasik (Vixie): bila keduanya dibatasi
 * (bukan `*`), tanggal cocok bila salah satu cocok.
 */
final class CronExpression
{
    /** @var array<int, array{min: int, max: int}> */
    private const FIELDS = [
        ['min' => 0, 'max' => 59],  // menit
        ['min' => 0, 'max' => 23],  // jam
        ['min' => 1, 'max' => 31],  // hari dalam bulan
        ['min' => 1, 'max' => 12],  // bulan
        ['min' => 0, 'max' => 7],   // hari dalam minggu (0 & 7 = Minggu)
    ];

    /** @var array<int, array<int, int>|null> Nilai yang diizinkan per field; null = semua nilai (`*`) */
    private array $allowed = [];

    private string $expression;

    public function __construct(string $expression)
    {
        $this->expression = trim($expression);

        $fields = preg_split('/\s+/', $this->expression) ?: [];
        if (count($fields) !== 5) {
            throw new InvalidArgumentException(
                "Ekspresi cron harus tepat 5 field (menit jam hari bulan hari-minggu), diberikan: '{$expression}'"
            );
        }

        foreach ($fields as $index => $field) {
            $this->allowed[$index] = $this->parseField($field, $index);
        }
    }

    public static function parse(string $expression): self
    {
        return new self($expression);
    }

    public function matches(DateTimeImmutable $dateTime): bool
    {
        $values = [
            (int) $dateTime->format('i'),
            (int) $dateTime->format('G'),
            (int) $dateTime->format('j'),
            (int) $dateTime->format('n'),
            (int) $dateTime->format('w'),
        ];

        if (!$this->fieldMatches(0, $values[0]) || !$this->fieldMatches(1, $values[1]) || !$this->fieldMatches(3, $values[3])) {
            return false;
        }

        $domRestricted = $this->allowed[2] !== null;
        $dowRestricted = $this->allowed[4] !== null;

        $domMatches = $this->fieldMatches(2, $values[2]);
        $dowMatches = $this->fieldMatches(4, $values[4]);

        if ($domRestricted && $dowRestricted) {
            return $domMatches || $dowMatches;
        }

        return $domMatches && $dowMatches;
    }

    public function expression(): string
    {
        return $this->expression;
    }

    /**
     * @return array<int, int>|null
     */
    private function parseField(string $field, int $index): ?array
    {
        if ($field === '*') {
            return null;
        }

        $min = self::FIELDS[$index]['min'];
        $max = self::FIELDS[$index]['max'];

        $values = [];
        foreach (explode(',', $field) as $part) {
            $part = trim($part);
            if ($part === '') {
                throw new InvalidArgumentException("Field cron kosong pada indeks {$index}: '{$field}'");
            }

            $step = 1;
            $range = $part;
            if (str_contains($part, '/')) {
                [$range, $stepRaw] = explode('/', $part, 2);
                if (!ctype_digit($stepRaw) || (int) $stepRaw < 1) {
                    throw new InvalidArgumentException("Step cron tidak valid pada field '{$field}'.");
                }
                $step = (int) $stepRaw;
            }

            if ($range === '*') {
                $start = $min;
                $end = $max;
            } elseif (preg_match('/^(\d+)-(\d+)$/', $range, $m)) {
                $start = (int) $m[1];
                $end = (int) $m[2];
            } elseif (ctype_digit($range)) {
                $start = $end = (int) $range;
            } else {
                throw new InvalidArgumentException("Field cron tidak valid: '{$field}'");
            }

            if ($start < $min || $end > $max || $start > $end) {
                throw new InvalidArgumentException(
                    "Nilai field cron di luar rentang {$min}-{$max}: '{$field}'"
                );
            }

            for ($value = $start; $value <= $end; $value += $step) {
                $values[] = $value;
            }
        }

        // Normalisasi Minggu: 7 diperlakukan sama dengan 0.
        if ($index === 4 && in_array(7, $values, true)) {
            $values = array_map(static fn(int $v): int => $v === 7 ? 0 : $v, $values);
        }

        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }

    private function fieldMatches(int $index, int $value): bool
    {
        $allowed = $this->allowed[$index];

        if ($allowed === null) {
            return true;
        }

        // Hari-minggu: Minggu bisa ditulis 0 atau 7.
        if ($index === 4 && $value === 0 && in_array(7, $allowed, true)) {
            return true;
        }

        return in_array($value, $allowed, true);
    }
}
