<?php

declare(strict_types=1);

namespace Jtech\Support;

use Throwable;

class Logger
{
    private static ?string $logPath = null;

    /**
     * Atur direktori penyimpanan log secara custom (opsional).
     * Default: {project_root}/storage/logs
     */
    public static function setPath(string $path): void
    {
        self::$logPath = rtrim($path, '/\\');
    }

    public static function getPath(): string
    {
        if (self::$logPath === null) {
            $root = defined('ROOTPATH') ? ROOTPATH : dirname(__DIR__, 2);
            self::$logPath = $root . '/storage/logs';
        }
        return self::$logPath;
    }

    public static function info(string $message, array $context = []): void
    {
        self::write('INFO', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::write('WARNING', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('ERROR', $message, $context);
    }

    public static function debug(string $message, array $context = []): void
    {
        $isDebug = (bool) Env::get('APP_DEBUG', false);
        if (!$isDebug) {
            return;
        }
        self::write('DEBUG', $message, $context);
    }

    /**
     * Helper khusus untuk mencatat Throwable / Exception beserta file, baris, dan stack trace.
     */
    public static function exception(Throwable $e, array $extraContext = []): void
    {
        $context = array_merge([
            'exception' => get_class($e),
            'file'      => $e->getFile(),
            'line'      => $e->getLine(),
            'code'      => $e->getCode(),
            'url'       => $_SERVER['REQUEST_URI'] ?? 'CLI',
            'method'    => $_SERVER['REQUEST_METHOD'] ?? 'CLI',
            'ip'        => $_SERVER['HTTP_CF_CONNECTING_IP']
                ?? $_SERVER['HTTP_X_FORWARDED_FOR']
                ?? $_SERVER['REMOTE_ADDR']
                ?? '127.0.0.1',
            'trace'     => $e->getTraceAsString(),
        ], $extraContext);

        self::write('ERROR', $e->getMessage(), $context);
    }

    private static function write(string $level, string $message, array $context = []): void
    {
        $dir = self::getPath();
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $date = date('Y-m-d');
        $timestamp = date('Y-m-d H:i:s');
        $file = "{$dir}/jtech-{$date}.log";

        $contextJson = '';
        if (!empty($context)) {
            $contextJson = ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $line = "[{$timestamp}] [{$level}] {$message}{$contextJson}" . PHP_EOL;

        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }
}
