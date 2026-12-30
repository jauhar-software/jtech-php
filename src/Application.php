<?php

declare(strict_types=1);

namespace Jtech;

use Jtech\Database\Connection;
use Jtech\Http\Request;
use Jtech\Http\Response;
use Jtech\Exceptions\Handler as ExceptionHandler;
use Jtech\Http\Route;

class Application
{
    protected string $rootPath;
    protected Request $request;
    protected Response $response;
    protected array $defaultMiddleware = [];
    protected array $aliasMiddleware = [];
    protected string $routePath;


    public function create(string $rootPath, string $route)
    {
        $this->rootPath = $rootPath;
        $this->request = new Request();
        $this->response = new Response();
        $this->routePath = $route;
        $this->bootstrapDatabase();
        $this->registerExceptionHandler();
        return $this;
    }

    protected function bootstrapDatabase(): void
    {
        $config = require $this->rootPath . "/config/db_connection.php";
        Connection::configure($config);
    }

    protected function registerExceptionHandler(): void
    {
        ExceptionHandler::register();
    }
    public function middleware(callable $callback)
    {
        $result = $callback();
        $this->aliasMiddleware = $result;
        return $this;
    }

    public function run(): void
    {
        require $this->rootPath . "/" . $this->routePath;
        foreach ($this->defaultMiddleware as $default) {
            Route::middleware($default);
        }
        Route::aliasMiddleware($this->aliasMiddleware);
        Route::dispatch($this->request->method(), $this->request->path());
    }
}
