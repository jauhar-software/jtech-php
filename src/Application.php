<?php

declare(strict_types=1);

namespace Jtech;

use Jtech\Database\Connection;
use Jtech\Exceptions\Handler as ExceptionHandler;
use Jtech\Http\Request;
use Jtech\Http\Route;
use Jtech\Middleware\BearerAuthMiddleware;
use Jtech\Middleware\CorsMiddleware;
use Jtech\Middleware\RateLimitMiddleware;
use Jtech\Middleware\RoleAccessMiddleware;
use Jtech\Middleware\ValidationExceptionMiddleware;
use Jtech\Support\Env;
use RuntimeException;

class Application
{
    protected string $rootPath;
    protected Request $request;
    protected string $routePath;

    /** @var array<int, string|callable> Middleware global untuk semua route */
    protected array $globalMiddleware = [
        CorsMiddleware::class,
        ValidationExceptionMiddleware::class,
    ];

    /** @var array<string, string|callable> Alias middleware bawaan framework */
    protected array $aliasMiddleware = [
        'auth' => BearerAuthMiddleware::class,
        'throtle' => RateLimitMiddleware::class,
        'throttle' => RateLimitMiddleware::class,
        'role' => RoleAccessMiddleware::class,
    ];

    public function create(string $rootPath, string $route): static
    {
        $this->rootPath = rtrim($rootPath, '/\\');

        if (!defined('ROOTPATH')) {
            define('ROOTPATH', $this->rootPath);
        }

        $envFile = $this->rootPath . '/.env';
        if (is_file($envFile)) {
            Env::load($envFile);
        }
        date_default_timezone_set((string) Env::get('APP_TIMEZONE', 'Asia/Jakarta'));

        $this->request = new Request();
        $this->routePath = $route;
        $this->bootstrapDatabase();
        $this->registerExceptionHandler();

        return $this;
    }

    protected function bootstrapDatabase(): void
    {
        $configFile = $this->rootPath . '/config/db_connection.php';
        if (!is_file($configFile)) {
            return;
        }

        $config = require $configFile;
        if (is_array($config) && $config !== []) {
            $default = isset($config['default']) ? 'default' : (string) array_key_first($config);
            Connection::configure($config, $default);
        }
    }

    protected function registerExceptionHandler(): void
    {
        ExceptionHandler::register();
    }

    /**
     * Atur middleware global, atau daftarkan alias lewat callback.
     *
     * Kompatibilitas: versi sebelumnya menerima callable yang mengembalikan
     * array alias. Bentuk itu tetap didukung; callback yang mengembalikan
     * null/array kosong kini aman (sebelumnya melempar TypeError).
     *
     * @param array<int, string|callable>|callable|null $middleware
     */
    public function middleware(array|callable|null $middleware = null): static
    {
        if ($middleware === null) {
            return $this;
        }

        if (is_callable($middleware)) {
            $result = $middleware();
            if (is_array($result) && $result !== []) {
                $this->aliasMiddleware = array_merge($this->aliasMiddleware, $result);
            }
            return $this;
        }

        $this->globalMiddleware = $middleware;
        return $this;
    }

    /**
     * Tambah/ubah alias middleware (dipakai di route sebagai string,
     * contoh: 'auth', 'throttle:5,1', 'role:admin').
     *
     * @param array<string, string|callable> $aliases
     */
    public function aliasMiddleware(array $aliases): static
    {
        $this->aliasMiddleware = array_merge($this->aliasMiddleware, $aliases);
        return $this;
    }

    public function request(): Request
    {
        return $this->request;
    }

    public function run(): void
    {
        Route::middleware($this->globalMiddleware);
        Route::aliasMiddleware($this->aliasMiddleware);

        $routeFile = is_file($this->routePath)
            ? $this->routePath
            : $this->rootPath . '/' . ltrim($this->routePath, '/\\');

        if (!is_file($routeFile)) {
            throw new RuntimeException("File route tidak ditemukan: {$routeFile}");
        }

        require $routeFile;

        Route::dispatch($this->request->method(), $this->request->path());
    }
}
