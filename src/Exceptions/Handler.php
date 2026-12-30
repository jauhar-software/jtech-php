<?php

declare(strict_types=1);

namespace Jtech\Exceptions;

use Throwable;
use ErrorException;
use Jtech\Http\Response;
use Jtech\Support\Env;
use Jtech\Support\Logger;

class Handler
{
    /**
     * Daftarkan sebagai Global Error & Exception Handler.
     * Panggil sekali di public/index.php sebelum Route::dispatch().
     */
    public static function register(): void
    {
        error_reporting(E_ALL);
        ini_set('display_errors', '0');

        set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        set_exception_handler(function (Throwable $e): void {
            self::render($e);
        });
    }

    public static function render(Throwable $e): void
    {
        Logger::exception($e);
        $appEnv = strtolower((string) Env::get('APP_ENV', 'production'));
        $isDebug = (bool) Env::get('APP_DEBUG', false);

        // Tampilkan detail error hanya jika APP_DEBUG=true atau bukan production
        $showDetails = $isDebug || in_array($appEnv, ['local', 'development', 'dev'], true);

        $statusCode = ($e->getCode() >= 400 && $e->getCode() < 600)
            ? (int) $e->getCode()
            : 500;

        if ($showDetails) {
            Response::error($e->getMessage(), $statusCode, [
                'exception' => get_class($e),
                'file'      => $e->getFile(),
                'line'      => $e->getLine(),
                'trace'     => explode("\n", $e->getTraceAsString()),
            ])->send();
            return;
        }

        // Mode Production (aman, tanpa bocor path server / stack trace)
        $safeMessage = $statusCode === 500
            ? 'Internal Server Error'
            : $e->getMessage();

        Response::error($safeMessage, $statusCode)->send();
    }
}
