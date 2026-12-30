<?php

declare(strict_types=1);

namespace Jtech\Middleware;

use Closure;
use Throwable;
use Jtech\Database\Connection;
use Jtech\Http\Request;
use Jtech\Http\Response;
use Jtech\Support\Env;

class RateLimitMiddleware
{
    private int $maxAttempts;
    private int $decaySeconds;
    private string $driver;
    private string $storagePath;
    private ?string $dbConnection;
    private string $dbTable = 'rate_limits';

    public function __construct(
        ?int $maxAttempts = null,
        ?int $decaySeconds = null,
        ?string $driver = null,
        ?string $dbConnection = null,
        ?string $storagePath = null
    ) {
        $this->maxAttempts = $maxAttempts ?? (int) Env::get('RATE_LIMIT_MAX', 60);
        $this->decaySeconds = $decaySeconds ?? (int) Env::get('RATE_LIMIT_DECAY', 60);
        $this->driver = strtolower($driver ?? (string) Env::get('RATE_LIMIT_DRIVER', 'file'));
        $this->dbConnection = $dbConnection ?? Env::get('RATE_LIMIT_CONNECTION', null);
        $this->storagePath = $storagePath
            ?? ((defined('ROOTPATH') ? ROOTPATH : dirname(__DIR__, 2)) . '/storage/cache/rate_limit');

        if ($this->driver === 'file' && !is_dir($this->storagePath)) {
            mkdir($this->storagePath, 0775, true);
        }
    }

    /**
     * @param string|int|null $maxAttempts  Contoh dari route "throttle:5,1" -> "5"
     * @param string|int|null $decayMinutes Contoh dari route "throttle:5,1" -> "1" (dalam menit)
     */
    public function handle(
        Request $request,
        Closure $next,
        string|int|null $maxAttempts = null,
        string|int|null $decayMinutes = null
    ): mixed {
        $limit = ($maxAttempts !== null && $maxAttempts !== '')
            ? max(1, (int) $maxAttempts)
            : $this->maxAttempts;

        $decay = ($decayMinutes !== null && $decayMinutes !== '')
            ? max(1, (int) $decayMinutes * 60)
            : $this->decaySeconds;

        $key = sha1($this->resolveRequestKey($request));
        $now = time();

        $state = $this->driver === 'database'
            ? $this->hitDatabase($key, $now, $limit, $decay)
            : $this->hitFile($key, $now, $limit, $decay);

        if ($state['blocked']) {
            return Response::error(
                'Too Many Requests. Silakan coba lagi beberapa saat.',
                429
            )
                ->header('X-RateLimit-Limit', (string) $limit)
                ->header('X-RateLimit-Remaining', '0')
                ->header('Retry-After', (string) $state['retry_after']);
        }

        $remaining = $state['remaining'];
        $response = $next($request);

        if ($response instanceof Response) {
            return $response
                ->header('X-RateLimit-Limit', (string) $limit)
                ->header('X-RateLimit-Remaining', (string) $remaining);
        }

        header("X-RateLimit-Limit: {$limit}");
        header("X-RateLimit-Remaining: {$remaining}");

        return $response;
    }

    private function hitDatabase(string $key, int $now, int $limit, int $decay): array
    {
        try {
            $conn = Connection::get($this->dbConnection);
            $resetAt = $now + $decay;

            // Satu statement atomik (unique rate_key): increment tidak bisa
            // hilang dan tidak ada jendela check-then-act antar proses.
            // Jendela berakhir bila reset_at <= now: attempts kembali ke 1.
            $driverName = (string) $conn->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);

            if ($driverName === 'sqlite') {
                $conn->query(
                    "INSERT INTO {$this->dbTable} (rate_key, attempts, reset_at) VALUES (?, 1, ?)
                     ON CONFLICT(rate_key) DO UPDATE SET
                        attempts = CASE WHEN {$this->dbTable}.reset_at <= ? THEN 1 ELSE {$this->dbTable}.attempts + 1 END,
                        reset_at = CASE WHEN {$this->dbTable}.reset_at <= ? THEN ? ELSE {$this->dbTable}.reset_at END",
                    [$key, $resetAt, $now, $now, $resetAt]
                );
            } else {
                $conn->query(
                    "INSERT INTO {$this->dbTable} (rate_key, attempts, reset_at) VALUES (?, 1, ?)
                     ON DUPLICATE KEY UPDATE
                        attempts = IF(reset_at <= ?, 1, attempts + 1),
                        reset_at = IF(reset_at <= ?, ?, reset_at)",
                    [$key, $resetAt, $now, $now, $resetAt]
                );
            }

            $row = $conn->query(
                "SELECT attempts, reset_at FROM {$this->dbTable} WHERE rate_key = ?",
                [$key]
            )->fetch();

            $attempts = (int) ($row['attempts'] ?? 1);
            $rowResetAt = (int) ($row['reset_at'] ?? $resetAt);
            $retryAfter = max(1, $rowResetAt - $now);

            if ($attempts > $limit) {
                return [
                    'blocked'     => true,
                    'remaining'   => 0,
                    'retry_after' => $retryAfter,
                ];
            }

            return [
                'blocked'     => false,
                'remaining'   => max(0, $limit - $attempts),
                'retry_after' => $retryAfter,
            ];
        } catch (Throwable) {
            return [
                'blocked'     => false,
                'remaining'   => $limit,
                'retry_after' => $decay,
            ];
        }
    }

    private function hitFile(string $key, int $now, int $limit, int $decay): array
    {
        $file = $this->storagePath . '/' . $key . '.json';
        $fp = fopen($file, 'c+');

        if ($fp === false) {
            return [
                'blocked'     => false,
                'remaining'   => $limit,
                'retry_after' => $decay,
            ];
        }

        try {
            flock($fp, LOCK_EX);

            $raw = stream_get_contents($fp);
            $data = $raw ? json_decode($raw, true) : null;

            if (!is_array($data) || !isset($data['reset_at']) || $now >= (int) $data['reset_at']) {
                $data = [
                    'attempts' => 0,
                    'reset_at' => $now + $decay,
                ];
            }

            $attempts = (int) $data['attempts'];
            $resetAt = (int) $data['reset_at'];
            $retryAfter = max(1, $resetAt - $now);

            if ($attempts >= $limit) {
                return [
                    'blocked'     => true,
                    'remaining'   => 0,
                    'retry_after' => $retryAfter,
                ];
            }

            $attempts++;
            $data['attempts'] = $attempts;

            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) json_encode($data));
            fflush($fp);

            return [
                'blocked'     => false,
                'remaining'   => max(0, $limit - $attempts),
                'retry_after' => $retryAfter,
            ];
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }



    private function resolveRequestKey(Request $request): string
    {
        $ip = $request->header('CF-Connecting-IP')
            ?? $request->header('X-Forwarded-For')
            ?? ($_SERVER['REMOTE_ADDR'] ?? 'unknown');

        if (str_contains($ip, ',')) {
            $ip = trim(explode(',', $ip, 2)[0]);
        }

        return $ip . '|' . $request->method() . '|' . $request->path();
    }
}
