<?php

declare(strict_types=1);

namespace Jtech\Support;

use ArrayAccess;
use Closure;

class Arr
{
    /**
     * Cek apakah nilai bisa diakses seperti array (array atau ArrayAccess).
     */
    public static function accessible(mixed $value): bool
    {
        return is_array($value) || $value instanceof ArrayAccess;
    }

    /**
     * Cek apakah key ada langsung di array (tanpa dot notation).
     */
    public static function exists(ArrayAccess|array $array, string|int $key): bool
    {
        if ($array instanceof ArrayAccess) {
            return $array->offsetExists($key);
        }

        return array_key_exists($key, $array);
    }

    /**
     * Mengambil item dari array menggunakan "dot" notation.
     */
    public static function get(ArrayAccess|array $array, string|int|null $key, mixed $default = null): mixed
    {
        if (!self::accessible($array)) {
            return $default instanceof Closure ? $default() : $default;
        }

        if ($key === null) {
            return $array;
        }

        if (self::exists($array, $key)) {
            return $array[$key];
        }

        if (!str_contains((string) $key, '.')) {
            return $default instanceof Closure ? $default() : $default;
        }

        foreach (explode('.', (string) $key) as $segment) {
            if (self::accessible($array) && self::exists($array, $segment)) {
                $array = $array[$segment];
            } else {
                return $default instanceof Closure ? $default() : $default;
            }
        }

        return $array;
    }

    /**
     * Menetapkan nilai ke dalam array menggunakan "dot" notation.
     */
    public static function set(array &$array, string|int|null $key, mixed $value): array
    {
        if ($key === null) {
            return $array = $value;
        }

        $keys = explode('.', (string) $key);

        foreach ($keys as $i => $segment) {
            if (count($keys) === 1) {
                break;
            }

            unset($keys[$i]);

            if (!isset($array[$segment]) || !is_array($array[$segment])) {
                $array[$segment] = [];
            }

            $array = &$array[$segment];
        }

        $array[array_shift($keys)] = $value;

        return $array;
    }

    /**
     * Cek apakah satu atau lebih key ada di array (mendukung dot notation).
     */
    public static function has(ArrayAccess|array $array, string|array $keys): bool
    {
        $keys = (array) $keys;

        if (!$array || empty($keys)) {
            return false;
        }

        foreach ($keys as $key) {
            $subArray = $array;

            if (self::exists($array, $key)) {
                continue;
            }

            foreach (explode('.', $key) as $segment) {
                if (self::accessible($subArray) && self::exists($subArray, $segment)) {
                    $subArray = $subArray[$segment];
                } else {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Menghapus satu atau lebih key dari array (mendukung dot notation).
     */
    public static function forget(array &$array, string|array $keys): void
    {
        $original = &$array;
        $keys = (array) $keys;

        if (empty($keys)) {
            return;
        }

        foreach ($keys as $key) {
            if (self::exists($array, $key)) {
                unset($array[$key]);
                continue;
            }

            $parts = explode('.', $key);
            $array = &$original;

            while (count($parts) > 1) {
                $part = array_shift($parts);

                if (isset($array[$part]) && is_array($array[$part])) {
                    $array = &$array[$part];
                } else {
                    continue 2;
                }
            }

            unset($array[array_shift($parts)]);
        }
    }

    /**
     * Mengambil hanya key tertentu dari array.
     */
    public static function only(array $array, string|array $keys): array
    {
        return array_intersect_key($array, array_flip((array) $keys));
    }

    /**
     * Mengambil semua item KECUALI key tertentu.
     */
    public static function except(array $array, string|array $keys): array
    {
        self::forget($array, $keys);
        return $array;
    }

    /**
     * Mengambil nilai satu kolom/key dari list array/object (mendukung dot notation).
     */
    public static function pluck(iterable $array, string $value, ?string $key = null): array
    {
        $results = [];

        foreach ($array as $item) {
            $itemValue = data_get($item, $value);

            if ($key === null) {
                $results[] = $itemValue;
            } else {
                $itemKey = data_get($item, $key);
                if (is_object($itemKey) && method_exists($itemKey, '__toString')) {
                    $itemKey = (string) $itemKey;
                }
                $results[$itemKey] = $itemValue;
            }
        }

        return $results;
    }

    /**
     * Mengubah array multidimensi menjadi array 1 dimensi dengan key dot notation.
     */
    public static function dot(iterable $array, string $prepend = ''): array
    {
        $results = [];

        foreach ($array as $key => $value) {
            if (is_array($value) && !empty($value)) {
                $results = array_merge($results, self::dot($value, $prepend . $key . '.'));
            } else {
                $results[$prepend . $key] = $value;
            }
        }

        return $results;
    }

    /**
     * Mengambil elemen pertama dari array (opsional dengan callback filter).
     */
    public static function first(iterable $array, ?callable $callback = null, mixed $default = null): mixed
    {
        if ($callback === null) {
            if (empty($array)) {
                return $default instanceof Closure ? $default() : $default;
            }

            foreach ($array as $item) {
                return $item;
            }
        }

        foreach ($array as $key => $value) {
            if ($callback($value, $key)) {
                return $value;
            }
        }

        return $default instanceof Closure ? $default() : $default;
    }

    /**
     * Mengambil elemen terakhir dari array (opsional dengan callback filter).
     */
    public static function last(array $array, ?callable $callback = null, mixed $default = null): mixed
    {
        if ($callback === null) {
            return empty($array)
                ? ($default instanceof Closure ? $default() : $default)
                : end($array);
        }

        return self::first(array_reverse($array, true), $callback, $default);
    }

    /**
     * Membungkus nilai menjadi array jika belum berupa array.
     */
    public static function wrap(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        return is_array($value) ? $value : [$value];
    }
}
