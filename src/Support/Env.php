<?php

declare(strict_types=1);

namespace Jtech\Support;

use RuntimeException;

class Env
{
    /** @var bool Menandakan apakah file .env sudah pernah di-load */
    private static bool $loaded = false;

    /** @var array<string, mixed> Cache nilai yang sudah di-parse */
    private static array $cache = [];

    /**
     * Memuat file .env ke dalam $_ENV, $_SERVER, dan putenv().
     */
    public static function load(string $filePath, bool $override = false): void
    {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            throw new RuntimeException("File .env tidak ditemukan atau tidak bisa dibaca: {$filePath}");
        }

        $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $line = trim($line);

            // Lewati komentar dan baris yang tidak memiliki '='
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $line, 2);
            $name = trim($name);
            $value = trim($value);

            // Hapus prefix 'export ' jika ada
            if (str_starts_with($name, 'export ')) {
                $name = trim(substr($name, 7));
            }

            if ($name === '') {
                continue;
            }

            // Jangan timpa env sistem yang sudah ada kecuali $override = true
            // (termasuk dari getenv() proses shell — di CLI server variabel OS
            // tidak selalu masuk $_ENV/$_SERVER, tapi getenv() selalu membacanya)
            if (!$override && (array_key_exists($name, $_ENV) || array_key_exists($name, $_SERVER) || getenv($name) !== false)) {
                continue;
            }

            $parsedValue = self::parseValue($value);

            self::$cache[$name] = $parsedValue;
            $_ENV[$name] = $parsedValue;
            $_SERVER[$name] = $parsedValue;

            if (is_bool($parsedValue)) {
                putenv("{$name}=" . ($parsedValue ? 'true' : 'false'));
            } elseif ($parsedValue === null) {
                putenv("{$name}=");
            } else {
                putenv("{$name}={$parsedValue}");
            }
        }

        self::$loaded = true;
    }

    /**
     * Mengambil nilai environment variable dengan fallback default.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, self::$cache)) {
            return self::$cache[$key];
        }

        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if ($value === false || $value === null) {
            return $default;
        }

        return is_string($value) ? self::castString($value) : $value;
    }

    /**
     * Memeriksa apakah key tertentu ada di environment (dan opsional tidak kosong).
     */
    public static function has(string $key, bool $allowEmpty = false): bool
    {
        $val = self::get($key);
        if ($val === null) {
            return false;
        }
        return $allowEmpty ? true : $val !== '';
    }

    /**
     * Memvalidasi daftar key wajib dan mengembalikan status masing-masing.
     *
     * @param string[] $requiredKeys
     * @return array{ok: bool, missing: string[], empty: string[]}
     */
    public static function check(array $requiredKeys = []): array
    {
        $missing = [];
        $empty = [];

        foreach ($requiredKeys as $key) {
            $exists = array_key_exists($key, $_ENV)
                || array_key_exists($key, $_SERVER)
                || getenv($key) !== false;

            if (!$exists) {
                $missing[] = $key;
                continue;
            }

            $val = self::get($key);
            if ($val === null || $val === '') {
                $empty[] = $key;
            }
        }

        return [
            'ok'      => empty($missing) && empty($empty),
            'missing' => $missing,
            'empty'   => $empty,
        ];
    }

    public static function isLoaded(): bool
    {
        return self::$loaded;
    }

    private static function parseValue(string $value): mixed
    {
        // Nilai dibungkus tanda kutip ganda "..." atau tunggal '...'
        if (
            (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
            (str_starts_with($value, "'") && str_ends_with($value, "'"))
        ) {
            $quote = $value[0];
            $inner = substr($value, 1, -1);

            // Jika tanda kutip ganda, lakukan variable expansion ${VAR}
            if ($quote === '"') {
                $inner = self::expandVariables($inner);
                $inner = str_replace(['\\n', '\\r', '\\t', '\\"'], ["\n", "\r", "\t", '"'], $inner);
            }

            return $inner;
        }

        // Hapus inline comment (# ...) pada nilai tanpa kutip
        if (str_contains($value, ' #')) {
            $value = trim(explode(' #', $value, 2)[0]);
        }

        $value = self::expandVariables($value);
        return self::castString($value);
    }

    private static function expandVariables(string $value): string
    {
        return (string) preg_replace_callback('/\$\{([A-Z0-9_]+)\}/i', function (array $matches) {
            $var = $matches[1];
            $resolved = self::get($var, '');
            return is_scalar($resolved) ? (string) $resolved : '';
        }, $value);
    }

    private static function castString(string $value): mixed
    {
        return match (strtolower($value)) {
            'true', '(true)'   => true,
            'false', '(false)' => false,
            'null', '(null)'   => null,
            'empty', '(empty)' => '',
            default            => $value,
        };
    }
}
