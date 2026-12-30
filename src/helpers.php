<?php

declare(strict_types=1);

use Jtech\Http\Request;
use Jtech\Support\Cache;
use Jtech\Support\Collection;
use Jtech\Support\Env;

if (!function_exists('env')) {
    /**
     * Mengambil nilai dari environment variable atau default value jika tidak ada.
     */
    function env(string $key, mixed $default = null): mixed
    {
        $value = Env::get($key, $default);
        if ($value === null) {
            return $default;
        }
        return $value;
    }
}

if (!function_exists('database_path')) {
    /**
     * Mengambil path ke direktori database.
     */
    function database_path(string $path = ''): string
    {
        $root = defined('ROOTPATH') ? ROOTPATH : dirname(__DIR__, 2);
        return $root . '/database' . ($path ? DIRECTORY_SEPARATOR . $path : '');
    }
}

if (!function_exists('class_banename_fallback')) {
    /**
     * Helper kecil internal untuk mengambil nama class tanpa namespace.
     */
    function class_basename_fallback(string $class): string
    {
        $parts = explode('\\', $class);
        return end($parts);
    }
}



if (!function_exists('request')) {
    /**
     * Mengambil instance Request aktif yang sama dengan yang digunakan di Router,
     * atau mengambil nilai input langsung jika $key diberikan.
     */
    function request(string|array|null $key = null, mixed $default = null): mixed
    {
        $request = Request::instance();

        if ($key === null) {
            return $request;
        }

        if (is_array($key)) {
            return method_exists($request, 'only')
                ? $request->only($key)
                : array_intersect_key($request->all(), array_flip($key));
        }

        return $request->input($key, $default) ?? $request->query($key, $default);
    }
}


if (!function_exists('data_get')) {
    /**
     * Mengambil item dari array atau object menggunakan "dot" notation.
     * Mendukung wildcard '*' dan default value (termasuk Closure).
     *
     * @param mixed                 $target
     * @param string|int|array|null $key
     * @param mixed                 $default
     * @return mixed
     */
    function data_get(mixed $target, string|int|array|null $key, mixed $default = null): mixed
    {
        if ($key === null) {
            return $target;
        }

        $segments = is_array($key) ? $key : explode('.', (string) $key);

        foreach ($segments as $i => $segment) {
            if ($segment === '*') {
                if (!is_iterable($target)) {
                    return $default instanceof Closure ? $default() : $default;
                }

                $result = [];
                $remainingKey = array_slice($segments, $i + 1);

                foreach ($target as $item) {
                    $result[] = empty($remainingKey)
                        ? $item
                        : data_get($item, $remainingKey, $default);
                }

                return in_array('*', $remainingKey, true)
                    ? array_merge(...array_map(fn($v) => is_array($v) ? $v : [$v], $result))
                    : $result;
            }

            if (is_array($target) && array_key_exists($segment, $target)) {
                $target = $target[$segment];
            } elseif ($target instanceof ArrayAccess && $target->offsetExists($segment)) {
                $target = $target[$segment];
            } elseif (is_object($target) && isset($target->{$segment})) {
                $target = $target->{$segment};
            } else {
                return $default instanceof Closure ? $default() : $default;
            }
        }

        return $target;
    }
}

if (!function_exists('collect')) {
    /**
     * Membuat instance Collection baru dari array / iterable.
     */
    function collect(mixed $value = []): Collection
    {
        return new Collection($value);
    }
}

if (!function_exists('cache')) {
    /**
     * Helper global:
     * - cache() -> return default CacheStore
     * - cache('key', 'default') -> get
     * - cache(['key' => 'val'], 600) -> put
     */
    function cache(string|array|null $key = null, mixed $defaultOrTtl = null): mixed
    {
        if ($key === null) {
            return Cache::store();
        }

        if (is_array($key)) {
            $ttl = is_int($defaultOrTtl) ? $defaultOrTtl : 3600;
            foreach ($key as $k => $v) {
                Cache::put($k, $v, $ttl);
            }
            return true;
        }

        return Cache::get($key, $defaultOrTtl);
    }
}


if (!function_exists('base_url')) {
    /**
     * Base URL aplikasi (tanpa trailing slash).
     *
     * Prioritas sumber:
     *  1. Env `APP_URL` bila diisi (mis. https://api.contoh.id) — selalu menang,
     *     berguna di produksi / di belakang proxy.
     *  2. Skema + host dari request saat ini (`HTTPS` atau header
     *     `X-Forwarded-Proto: https`, host dari `HTTP_HOST` yang disanitasi).
     *  3. `http://localhost` sebagai fallback (konteks CLI tanpa request HTTP).
     *
     * Contoh:
     *   base_url()                          // "http://localhost:8000"
     *   base_url('api/v1/spk/saw/calculate') // "http://localhost:8000/api/v1/spk/saw/calculate"
     *   base_url('/docs')                    // sama, slash awal path tidak masalah
     *
     * Path yang sudah berupa URL absolut (ada skema) dikembalikan apa adanya.
     */
    function base_url(string $path = ''): string
    {
        if ($path !== '' && preg_match('#^[a-z][a-z0-9+.-]*://#i', $path)) {
            return $path;
        }

        $base = env('APP_URL');
        if (!is_string($base) || trim($base) === '') {
            $forwardedProto = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
            $scheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $forwardedProto === 'https')
                ? 'https'
                : 'http';
            $host = preg_replace('/[^A-Za-z0-9.:-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
            $base = $host !== '' ? $scheme . '://' . $host : 'http://localhost';
        }

        $base = rtrim($base, '/');

        return $path === '' ? $base : $base . '/' . ltrim($path, '/');
    }
}

if (!function_exists('format_response_time')) {
    /**
     * Memformat selisih waktu (dalam detik float dari microtime(true)) menjadi milidetik (ms).
     *
     * Contoh:
     *   format_response_time(microtime(true) - $start)             // "12.34 ms"
     *   format_response_time(microtime(true) - $start, 0)          // "12 ms"
     *   format_response_time(microtime(true) - $start, 2, false)   // 12.34 (float)
     */
    function format_response_time(float $seconds, int $precision = 2, bool $withUnit = true): string|float
    {
        $ms = round($seconds * 1000, $precision);

        if (!$withUnit) {
            return $ms;
        }

        return number_format($ms, $precision, '.', '') . ' ms';
    }
}
