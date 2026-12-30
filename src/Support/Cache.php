<?php

declare(strict_types=1);

namespace Jtech\Support;

use Closure;
use InvalidArgumentException;
use RuntimeException;

class Cache
{
    private static ?string $defaultDriver = 'file';
    private static array $drivers = [];
    private static array $config = [
        'file' => [
            'path' => null,
        ],
        'redis' => [
            'host' => '127.0.0.1',
            'port' => 6379,
            'password' => null,
            'database' => 0,
            'prefix' => 'jtech_cache:',
        ],
        'apcu' => [
            'prefix' => 'jtech_cache:',
        ],
    ];

    /**
     * Override konfigurasi default (misal di bootstrap/index.php).
     */
    public static function configure(array $config, ?string $defaultDriver = null): void
    {
        self::$config = array_replace_recursive(self::$config, $config);
        if ($defaultDriver !== null) {
            self::$defaultDriver = $defaultDriver;
        }
    }

    /**
     * Memilih driver spesifik secara dinamis: Cache::store('redis')->get('key')
     */
    public static function store(?string $driver = null): CacheStore
    {
        $driver = $driver ?? self::$defaultDriver ?? 'file';

        if (!isset(self::$drivers[$driver])) {
            $filePath = self::$config['file']['path']
                ?? ((defined('ROOTPATH') ? ROOTPATH : dirname(__DIR__, 2)) . '/storage/cache');
            self::$drivers[$driver] = match ($driver) {
                'file'  => new FileCacheStore($filePath),
                'array' => new ArrayCacheStore(),
                'apcu'  => new ApcuCacheStore(self::$config['apcu']['prefix'] ?? 'jtech_cache:'),
                'redis' => new RedisCacheStore(self::$config['redis']),
                default => throw new InvalidArgumentException("Cache driver '{$driver}' tidak didukung."),
            };
        }

        return self::$drivers[$driver];
    }

    // ---------------------------------------------------------
    // Static Facade Shortcuts (ke default driver)
    // ---------------------------------------------------------

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::store()->get($key, $default);
    }

    public static function put(string $key, mixed $value, int $ttlSeconds = 3600): bool
    {
        return self::store()->put($key, $value, $ttlSeconds);
    }

    public static function forever(string $key, mixed $value): bool
    {
        return self::store()->put($key, $value, 0); // 0 = tanpa expired
    }

    public static function has(string $key): bool
    {
        return self::store()->has($key);
    }

    public static function forget(string $key): bool
    {
        return self::store()->forget($key);
    }

    public static function flush(): bool
    {
        return self::store()->flush();
    }

    /**
     * Ambil dari cache jika ada; jika tidak, jalankan callback & simpan hasilnya.
     */
    public static function remember(string $key, int $ttlSeconds, Closure $callback): mixed
    {
        return self::store()->remember($key, $ttlSeconds, $callback);
    }

    /**
     * Ambil dari cache jika ada; jika tidak, jalankan callback & simpan selamanya.
     */
    public static function rememberForever(string $key, Closure $callback): mixed
    {
        return self::store()->remember($key, 0, $callback);
    }

    /**
     * Ambil data lalu langsung hapus dari cache (one-time read, atomik
     * pada file store: hanya satu proses yang menerima nilai).
     */
    public static function pull(string $key, mixed $default = null): mixed
    {
        return self::store()->pull($key, $default);
    }

    public static function increment(string $key, int $amount = 1): int
    {
        return self::store()->increment($key, $amount);
    }

    public static function decrement(string $key, int $amount = 1): int
    {
        return self::increment($key, -$amount);
    }
}

interface CacheStore
{
    public function get(string $key, mixed $default = null): mixed;
    public function put(string $key, mixed $value, int $ttlSeconds = 3600): bool;
    public function has(string $key): bool;
    public function forget(string $key): bool;
    public function flush(): bool;
    public function remember(string $key, int $ttlSeconds, Closure $callback): mixed;
    public function pull(string $key, mixed $default = null): mixed;
    public function increment(string $key, int $amount = 1): int;
}

class FileCacheStore implements CacheStore
{
    private string $directory;

    public function __construct(string $directory)
    {
        $this->directory = rtrim($directory, '/\\');
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0775, true);
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $file = $this->getPath($key);
        $fp = @fopen($file, 'c+b');
        if ($fp === false) {
            return $default instanceof Closure ? $default() : $default;
        }

        try {
            // Shared lock: penulis (LOCK_EX via put) tidak bisa sedang
            // menulis di tengah pembacaan, jadi payload tidak pernah
            // terbaca separuh oleh proses lain.
            flock($fp, LOCK_SH);
            $payload = $this->readPayload($fp);
            $valid = is_array($payload)
                && array_key_exists('expires_at', $payload)
                && array_key_exists('value', $payload)
                && ($payload['expires_at'] === 0 || time() < $payload['expires_at']);

            if (!$valid) {
                // Bersihkan hanya setelah naik ke exclusive lock.
                flock($fp, LOCK_EX);
                ftruncate($fp, 0);
                fflush($fp);
                return $default instanceof Closure ? $default() : $default;
            }

            return $payload['value'];
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    public function pull(string $key, mixed $default = null): mixed
    {
        $fp = @fopen($this->getPath($key), 'c+b');
        if ($fp === false) {
            return $default instanceof Closure ? $default() : $default;
        }

        try {
            flock($fp, LOCK_EX);
            $payload = $this->readPayload($fp);
            ftruncate($fp, 0);
            fflush($fp);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }

        if (!is_array($payload)
            || !array_key_exists('expires_at', $payload)
            || !array_key_exists('value', $payload)
            || ($payload['expires_at'] !== 0 && time() >= $payload['expires_at'])) {
            return $default instanceof Closure ? $default() : $default;
        }

        return $payload['value'];
    }

    public function increment(string $key, int $amount = 1): int
    {
        $fp = @fopen($this->getPath($key), 'c+b');
        if ($fp === false) {
            throw new \RuntimeException('Tidak dapat membuka file cache untuk increment.');
        }

        try {
            flock($fp, LOCK_EX);
            $payload = $this->readPayload($fp);
            $valid = is_array($payload)
                && array_key_exists('expires_at', $payload)
                && array_key_exists('value', $payload)
                && ($payload['expires_at'] === 0 || time() < $payload['expires_at']);
            $current = $valid ? (int) $payload['value'] : 0;
            $expiresAt = $valid ? (int) $payload['expires_at'] : time() + 3600;
            $next = $current + $amount;

            rewind($fp);
            ftruncate($fp, 0);
            fwrite($fp, serialize(['expires_at' => $expiresAt, 'value' => $next]));
            fflush($fp);
            return $next;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /** Baca payload dari handle yang sudah terkunci. @return array<string,mixed>|null */
    private function readPayload($fp): ?array
    {
        rewind($fp);
        $raw = stream_get_contents($fp);
        if ($raw === false || $raw === '') {
            return null;
        }
        $payload = @unserialize($raw, ['allowed_classes' => true]);
        return is_array($payload) ? $payload : null;
    }

    public function put(string $key, mixed $value, int $ttlSeconds = 3600): bool
    {
        $expiresAt = $ttlSeconds > 0 ? time() + $ttlSeconds : 0;
        $payload = serialize([
            'expires_at' => $expiresAt,
            'value'      => $value,
        ]);

        return file_put_contents($this->getPath($key), $payload, LOCK_EX) !== false;
    }

    public function has(string $key): bool
    {
        $marker = new \stdClass();
        return $this->get($key, $marker) !== $marker;
    }

    public function forget(string $key): bool
    {
        $file = $this->getPath($key);
        return is_file($file) ? @unlink($file) : false;
    }

    public function flush(): bool
    {
        $files = glob($this->directory . '/*.cache') ?: [];
        foreach ($files as $file) {
            @unlink($file);
        }
        return true;
    }

    public function remember(string $key, int $ttlSeconds, Closure $callback): mixed
    {
        $marker = new \stdClass();
        $value = $this->get($key, $marker);

        if ($value !== $marker) {
            return $value;
        }

        $value = $callback();
        $this->put($key, $value, $ttlSeconds);

        return $value;
    }

    private function getPath(string $key): string
    {
        return $this->directory . '/' . sha1($key) . '.cache';
    }
}

class ArrayCacheStore implements CacheStore
{
    private array $storage = [];

    public function get(string $key, mixed $default = null): mixed
    {
        if (!isset($this->storage[$key])) {
            return $default instanceof Closure ? $default() : $default;
        }

        $item = $this->storage[$key];
        if ($item['expires_at'] !== 0 && time() >= $item['expires_at']) {
            unset($this->storage[$key]);
            return $default instanceof Closure ? $default() : $default;
        }

        return $item['value'];
    }

    public function put(string $key, mixed $value, int $ttlSeconds = 3600): bool
    {
        $this->storage[$key] = [
            'expires_at' => $ttlSeconds > 0 ? time() + $ttlSeconds : 0,
            'value'      => $value,
        ];
        return true;
    }

    public function has(string $key): bool
    {
        $marker = new \stdClass();
        return $this->get($key, $marker) !== $marker;
    }

    public function forget(string $key): bool
    {
        unset($this->storage[$key]);
        return true;
    }

    public function pull(string $key, mixed $default = null): mixed
    {
        $value = $this->get($key, $default);
        unset($this->storage[$key]);
        return $value;
    }

    public function increment(string $key, int $amount = 1): int
    {
        $next = (int) $this->get($key, 0) + $amount;
        $this->put($key, $next, 3600);
        return $next;
    }

    public function flush(): bool
    {
        $this->storage = [];
        return true;
    }

    public function remember(string $key, int $ttlSeconds, Closure $callback): mixed
    {
        $marker = new \stdClass();
        $value = $this->get($key, $marker);

        if ($value !== $marker) {
            return $value;
        }

        $value = $callback();
        $this->put($key, $value, $ttlSeconds);

        return $value;
    }
}

class ApcuCacheStore implements CacheStore
{
    public function __construct(private string $prefix = 'jtech_cache:')
    {
        if (!extension_loaded('apcu') || !apcu_enabled()) {
            throw new RuntimeException('Ekstensi APCu tidak aktif atau tidak terpasang.');
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $success = false;
        $value = apcu_fetch($this->prefix . $key, $success);
        return $success ? $value : ($default instanceof Closure ? $default() : $default);
    }

    public function put(string $key, mixed $value, int $ttlSeconds = 3600): bool
    {
        return apcu_store($this->prefix . $key, $value, $ttlSeconds);
    }

    public function has(string $key): bool
    {
        return apcu_exists($this->prefix . $key);
    }

    public function forget(string $key): bool
    {
        return apcu_delete($this->prefix . $key);
    }

    public function pull(string $key, mixed $default = null): mixed
    {
        $success = false;
        $value = apcu_fetch($this->prefix . $key, $success);
        if ($success) {
            apcu_delete($this->prefix . $key);
            return $value;
        }
        return $default instanceof Closure ? $default() : $default;
    }

    public function increment(string $key, int $amount = 1): int
    {
        $success = null;
        $value = apcu_inc($this->prefix . $key, $amount, $success, 3600);
        if ($success) {
            return (int) $value;
        }
        $this->put($key, $amount, 3600);
        return $amount;
    }

    public function flush(): bool
    {
        return apcu_clear_cache();
    }

    public function remember(string $key, int $ttlSeconds, Closure $callback): mixed
    {
        $marker = new \stdClass();
        $value = $this->get($key, $marker);

        if ($value !== $marker) {
            return $value;
        }

        $value = $callback();
        $this->put($key, $value, $ttlSeconds);

        return $value;
    }
}

class RedisCacheStore implements CacheStore
{
    private \Redis $redis;
    private string $prefix;

    public function __construct(array $config)
    {
        if (!extension_loaded('redis')) {
            throw new RuntimeException('Ekstensi PHP Redis tidak terpasang.');
        }

        $this->redis = new \Redis();
        $this->redis->connect($config['host'] ?? '127.0.0.1', (int) ($config['port'] ?? 6379));

        if (!empty($config['password'])) {
            $this->redis->auth($config['password']);
        }
        if (isset($config['database'])) {
            $this->redis->select((int) $config['database']);
        }

        $this->prefix = $config['prefix'] ?? 'jtech_cache:';
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $raw = $this->redis->get($this->prefix . $key);
        if ($raw === false) {
            return $default instanceof Closure ? $default() : $default;
        }
        return @unserialize($raw, ['allowed_classes' => true]);
    }

    public function put(string $key, mixed $value, int $ttlSeconds = 3600): bool
    {
        $serialized = serialize($value);
        return $ttlSeconds > 0
            ? $this->redis->setex($this->prefix . $key, $ttlSeconds, $serialized)
            : $this->redis->set($this->prefix . $key, $serialized);
    }

    public function has(string $key): bool
    {
        return (bool) $this->redis->exists($this->prefix . $key);
    }

    public function forget(string $key): bool
    {
        return $this->redis->del($this->prefix . $key) > 0;
    }

    public function pull(string $key, mixed $default = null): mixed
    {
        $raw = method_exists($this->redis, 'getDel')
            ? $this->redis->getDel($this->prefix . $key)
            : $this->redis->get($this->prefix . $key);
        if ($raw === false || $raw === null) {
            return $default instanceof Closure ? $default() : $default;
        }
        if (!method_exists($this->redis, 'getDel')) {
            $this->redis->del($this->prefix . $key);
        }
        $value = @unserialize((string) $raw, ['allowed_classes' => true]);
        return $value === false ? ($default instanceof Closure ? $default() : $default) : $value;
    }

    public function increment(string $key, int $amount = 1): int
    {
        // Nilai tersimpan serialized; best-effort via baca-tulis
        // (driver Redis tidak dipakai konfigurasi saat ini).
        $next = (int) $this->get($key, 0) + $amount;
        $this->put($key, $next, 3600);
        return $next;
    }

    public function flush(): bool
    {
        return $this->redis->flushDB();
    }

    public function remember(string $key, int $ttlSeconds, Closure $callback): mixed
    {
        $marker = new \stdClass();
        $value = $this->get($key, $marker);

        if ($value !== $marker) {
            return $value;
        }

        $value = $callback();
        $this->put($key, $value, $ttlSeconds);

        return $value;
    }
}
