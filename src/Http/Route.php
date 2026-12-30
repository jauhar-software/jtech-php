<?php

declare(strict_types=1);

namespace Jtech\Http;

use Closure;
use ReflectionClass;
use ReflectionMethod;
use ReflectionFunction;
use ReflectionNamedType;
use RuntimeException;
use JsonSerializable;
use Jtech\Database\Model;

class Route
{
    /** @var array<int, array<string, mixed>> Daftar semua route yang terdaftar */
    private static array $routes = [];

    /** @var array<string, int> Mapping nama route => index di $routes */
    private static array $namedRoutes = [];

    /** @var array<int, array{prefix: string, middleware: array, as: string}> Stack untuk nested group */
    private static array $groupStack = [];

    /** @var array<int, string|callable> Middleware global untuk semua route */
    private static array $globalMiddleware = [];

    /** @var array<string, string|callable> Alias middleware (contoh: 'auth' => AuthMiddleware::class) */
    private static array $middlewareAliases = [];

    /** @var int|null Index route terakhir yang didaftarkan (untuk chaining ->name() / ->middleware() / ->where()) */
    private static ?int $lastRouteIndex = null;
    /** @var Closure|null Callback custom saat route tidak ditemukan (404) */
    private static ?Closure $fallback = null;

    /**
     * Daftarkan middleware global atau chaining pada route terakhir.
     */
    public static function middleware(string|array|callable $middleware): self
    {
        $middlewares = is_array($middleware) ? $middleware : [$middleware];

        if (self::$lastRouteIndex !== null && isset(self::$routes[self::$lastRouteIndex])) {
            self::$routes[self::$lastRouteIndex]['middleware'] = array_merge(
                self::$routes[self::$lastRouteIndex]['middleware'],
                $middlewares
            );
            return new self();
        }

        self::$globalMiddleware = array_merge(self::$globalMiddleware, $middlewares);
        return new self();
    }

    /**
     * Daftarkan alias middleware.
     * Contoh: Route::aliasMiddleware(['auth' => \App\Middleware\AuthMiddleware::class]);
     */
    public static function aliasMiddleware(array $aliases): void
    {
        self::$middlewareAliases = array_merge(self::$middlewareAliases, $aliases);
    }

    // ---------------------------------------------------------
    // HTTP Verb Registrations
    // ---------------------------------------------------------

    public static function get(string $uri, callable|array|string $action): self
    {
        return self::addRoute(['GET', 'HEAD'], $uri, $action);
    }

    public static function post(string $uri, callable|array|string $action): self
    {
        return self::addRoute(['POST'], $uri, $action);
    }

    public static function put(string $uri, callable|array|string $action): self
    {
        return self::addRoute(['PUT'], $uri, $action);
    }

    public static function patch(string $uri, callable|array|string $action): self
    {
        return self::addRoute(['PATCH'], $uri, $action);
    }

    public static function delete(string $uri, callable|array|string $action): self
    {
        return self::addRoute(['DELETE'], $uri, $action);
    }

    public static function options(string $uri, callable|array|string $action): self
    {
        return self::addRoute(['OPTIONS'], $uri, $action);
    }

    public static function any(string $uri, callable|array|string $action): self
    {
        return self::addRoute(['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], $uri, $action);
    }

    /**
     * Daftarkan route untuk beberapa HTTP method sekaligus.
     * Contoh: Route::match(['GET', 'POST'], '/search', [SearchController::class, 'index']);
     */
    public static function match(array $methods, string $uri, callable|array|string $action): self
    {
        $methods = array_map('strtoupper', $methods);
        return self::addRoute($methods, $uri, $action);
    }

    /**
     * Shortcut REST API Resource (index, store, show, update, destroy).
     * Contoh: Route::apiResource('providers', ApiProviderController::class);
     */
    public static function apiResource(string $name, string $controller, array $options = []): void
    {
        $cleanName = trim($name, '/');
        $param = '{id}';
        $only = $options['only'] ?? ['index', 'store', 'show', 'update', 'destroy'];
        $except = $options['except'] ?? [];

        $allowed = fn(string $method): bool => in_array($method, $only, true) && !in_array($method, $except, true);

        if ($allowed('index') && method_exists($controller, 'index')) {
            self::get($cleanName, [$controller, 'index'])->name("{$cleanName}.index");
        }
        if ($allowed('store') && method_exists($controller, 'store')) {
            self::post($cleanName, [$controller, 'store'])->name("{$cleanName}.store");
        }
        if ($allowed('show') && method_exists($controller, 'show')) {
            self::get("{$cleanName}/{$param}", [$controller, 'show'])->name("{$cleanName}.show");
        }
        if ($allowed('update') && method_exists($controller, 'update')) {
            self::match(['PUT', 'PATCH'], "{$cleanName}/{$param}", [$controller, 'update'])->name("{$cleanName}.update");
        }
        if ($allowed('destroy') && method_exists($controller, 'destroy')) {
            self::delete("{$cleanName}/{$param}", [$controller, 'destroy'])->name("{$cleanName}.destroy");
        }
    }

    /**
     * Grouping route dengan prefix, middleware, dan/atau name prefix ('as').
     */
    public static function group(array $attributes, Closure $callback): void
    {
        $prefix = isset($attributes['prefix']) ? '/' . trim($attributes['prefix'], '/') : '';
        $middleware = isset($attributes['middleware'])
            ? (is_array($attributes['middleware']) ? $attributes['middleware'] : [$attributes['middleware']])
            : [];
        $as = $attributes['as'] ?? $attributes['name'] ?? '';

        self::$groupStack[] = [
            'prefix'     => $prefix,
            'middleware' => $middleware,
            'as'         => $as,
        ];

        $callback();

        array_pop(self::$groupStack);
        self::$lastRouteIndex = null;
    }

    /**
     * Memberi nama pada route terakhir (otomatis tergabung dengan 'as' dari group).
     */
    public function name(string $name): self
    {
        if (self::$lastRouteIndex !== null && isset(self::$routes[self::$lastRouteIndex])) {
            $namePrefix = '';
            foreach (self::$groupStack as $group) {
                $namePrefix .= $group['as'] ?? '';
            }

            $fullName = $namePrefix . $name;
            self::$routes[self::$lastRouteIndex]['name'] = $fullName;
            self::$namedRoutes[$fullName] = self::$lastRouteIndex;
        }
        return $this;
    }

    /**
     * Menambahkan regex constraint pada parameter route terakhir.
     * Contoh: ->where('id', '[0-9]+') atau ->where(['id' => '[0-9]+', 'slug' => '[a-z-]+'])
     */
    public function where(string|array $param, ?string $pattern = null): self
    {
        if (self::$lastRouteIndex === null || !isset(self::$routes[self::$lastRouteIndex])) {
            return $this;
        }

        $rules = is_array($param) ? $param : [$param => $pattern];
        $route = &self::$routes[self::$lastRouteIndex];

        foreach ($rules as $key => $regex) {
            if ($regex !== null) {
                $route['wheres'][$key] = $regex;
            }
        }

        $route['regex'] = self::compileRegex($route['uri'], $route['wheres']);

        return $this;
    }

    public function whereNumber(string|array $params): self
    {
        foreach ((array) $params as $param) {
            $this->where($param, '[0-9]+');
        }
        return $this;
    }

    public function whereAlphaNumeric(string|array $params): self
    {
        foreach ((array) $params as $param) {
            $this->where($param, '[a-zA-Z0-9_-]+');
        }
        return $this;
    }

    /**
     * Menghasilkan URL dari named route.
     */
    public static function url(string $name, array $params = []): string
    {
        if (!isset(self::$namedRoutes[$name])) {
            throw new RuntimeException("Named route '{$name}' tidak ditemukan.");
        }

        $uri = self::$routes[self::$namedRoutes[$name]]['uri'];
        foreach ($params as $key => $val) {
            $uri = str_replace("{{$key}}", urlencode((string) $val), $uri);
        }

        return $uri;
    }

    /**
     * Menambahkan route baru ke dalam registry.
     */
    private static function addRoute(array $methods, string $uri, callable|array|string $action): self
    {
        $prefix = '';
        $groupMiddleware = [];

        foreach (self::$groupStack as $group) {
            $prefix .= $group['prefix'];
            $groupMiddleware = array_merge($groupMiddleware, $group['middleware']);
        }

        $fullUri = '/' . trim($prefix . '/' . trim($uri, '/'), '/');
        if ($fullUri !== '/') {
            $fullUri = rtrim($fullUri, '/');
        }

        self::$routes[] = [
            'methods'    => $methods,
            'uri'        => $fullUri,
            'regex'      => self::compileRegex($fullUri, []),
            'action'     => $action,
            'middleware' => $groupMiddleware,
            'name'       => null,
            'wheres'     => [],
        ];

        self::$lastRouteIndex = count(self::$routes) - 1;
        return new self();
    }

    private static function compileRegex(string $uri, array $wheres): string
    {
        $pattern = preg_replace_callback('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', function (array $matches) use ($wheres): string {
            $name = $matches[1];
            $subPattern = $wheres[$name] ?? '[^/]+';
            return "(?P<{$name}>{$subPattern})";
        }, $uri);

        return '#^' . $pattern . '$#';
    }

    /**
     * Menjalankan Router untuk mencocokkan request saat ini.
     */
    public static function dispatch(?string $method = null, ?string $uri = null): void
    {
        $method = strtoupper($method ?? ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $rawUri = $uri ?? ($_SERVER['REQUEST_URI'] ?? '/');
        $path = '/' . trim((string) parse_url($rawUri, PHP_URL_PATH), '/');
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }

        $matchedRoute = null;
        $params = [];

        foreach (self::$routes as $route) {
            if (!in_array($method, $route['methods'], true)) {
                continue;
            }

            if (preg_match($route['regex'], $path, $matches)) {
                $matchedRoute = $route;
                foreach ($matches as $key => $value) {
                    if (is_string($key)) {
                        $params[$key] = urldecode($value);
                    }
                }
                break;
            }
        }

        if ($matchedRoute === null) {
            if (self::$fallback !== null) {
                self::sendResponse(self::invokeAction(self::$fallback, [], new Request()));
                return;
            }
            self::sendResponse(Response::error('Route tidak ditemukan.', 404), 404);
            return;
        }

        $middlewares = array_merge(self::$globalMiddleware, $matchedRoute['middleware']);
        $request = new Request($params);
        Request::setInstance($request);

        $destination = function (Request $req) use ($matchedRoute, $params) {
            return self::invokeAction($matchedRoute['action'], $params, $req);
        };

        $pipeline = array_reduce(
            array_reverse($middlewares),
            function (Closure $next, string|callable $middleware) {
                return function (Request $req) use ($middleware, $next) {
                    $params = [];
                    $target = $middleware;

                    if (is_string($middleware) && str_contains($middleware, ':')) {
                        [$alias, $paramString] = explode(':', $middleware, 2);
                        $target = trim($alias);
                        $params = array_map('trim', explode(',', $paramString));
                    }

                    $resolved = is_string($target) && isset(self::$middlewareAliases[$target])
                        ? self::$middlewareAliases[$target]
                        : $target;

                    if (is_callable($resolved)) {
                        return $resolved($req, $next, ...$params);
                    }

                    if (is_string($resolved) && class_exists($resolved)) {
                        $instance = self::resolveClass($resolved);
                        return $instance->handle($req, $next, ...$params);
                    }

                    throw new RuntimeException(
                        "Middleware tidak valid: " . (is_string($middleware) ? $middleware : 'Closure')
                    );
                };
            },
            $destination
        );

        $response = $pipeline($request);
        self::sendResponse($response);
    }

    /**
     * Eksekusi Action (Closure, [Controller::class, 'method'], atau 'Controller@method')
     * lengkap dengan Auto Init Class (DI) & Route Model Binding.
     */
    private static function invokeAction(callable|array|string $action, array $routeParams, Request $request): mixed
    {
        if ($action instanceof Closure) {
            $reflection = new ReflectionFunction($action);
            $args = self::resolveDependencies($reflection->getParameters(), $routeParams, $request);
            return $action(...$args);
        }

        if (is_string($action) && str_contains($action, '@')) {
            [$class, $method] = explode('@', $action, 2);
            $action = [$class, $method];
        }

        if (is_array($action) && count($action) === 2) {
            [$class, $method] = $action;
            $controller = is_object($class) ? $class : self::resolveClass($class);
            $reflection = new ReflectionMethod($controller, $method);
            $args = self::resolveDependencies($reflection->getParameters(), $routeParams, $request);
            return $controller->{$method}(...$args);
        }

        if (is_callable($action)) {
            return $action($request, ...array_values($routeParams));
        }

        throw new RuntimeException('Action route tidak valid.');
    }

    /**
     * Auto Init Class menggunakan Reflection (rekursif constructor DI).
     */
    public static function resolveClass(string $className): object
    {
        $reflection = new ReflectionClass($className);

        if (!$reflection->isInstantiable()) {
            throw new RuntimeException("Class '{$className}' tidak dapat diinisialisasi.");
        }

        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return new $className();
        }

        $deps = [];
        foreach ($constructor->getParameters() as $param) {
            $type = $param->getType();

            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $deps[] = self::resolveClass($type->getName());
            } elseif ($param->isDefaultValueAvailable()) {
                $deps[] = $param->getDefaultValue();
            } else {
                throw new RuntimeException(
                    "Tidak dapat me-resolve parameter '\${$param->getName()}' pada constructor '{$className}'."
                );
            }
        }

        return $reflection->newInstanceArgs($deps);
    }

    /**
     * Resolving parameter method: Route Model Binding, Auto Init Class, atau parameter URI biasa.
     */
    private static function resolveDependencies(array $parameters, array $routeParams, Request $request): array
    {
        $args = [];

        foreach ($parameters as $param) {
            $name = $param->getName();
            $type = $param->getType();

            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $typeName = $type->getName();

                // 1. Implicit Route Model Binding (turunan Jtech\Database\Model)
                if (is_subclass_of($typeName, Model::class) && array_key_exists($name, $routeParams)) {
                    $id = $routeParams[$name];
                    /** @var Model|null $model */
                    $model = $typeName::find($id);

                    if ($model === null) {
                        if ($param->allowsNull()) {
                            $args[] = null;
                            continue;
                        }
                        $modelName = basename(str_replace('\\', '/', $typeName));
                        self::sendResponse([
                            'error' => "{$modelName} dengan ID '{$id}' tidak ditemukan.",
                        ], 404);
                        exit;
                    }

                    $args[] = $model;
                    continue;
                }

                if ($typeName === Request::class) {
                    $args[] = $request;
                    continue;
                }

                // 2. Auto Init Class (Dependency Injection di method)
                $args[] = self::resolveClass($typeName);
                continue;
            }

            // 3. Inject $request jika parameter bernama 'request'
            if ($name === 'request') {
                $args[] = $request;
                continue;
            }

            // 4. Parameter URI biasa (contoh: {id}, {slug})
            if (array_key_exists($name, $routeParams)) {
                $val = $routeParams[$name];
                if ($type instanceof ReflectionNamedType && $type->getName() === 'int') {
                    $val = (int) $val;
                } elseif ($type instanceof ReflectionNamedType && $type->getName() === 'float') {
                    $val = (float) $val;
                }
                $args[] = $val;
                continue;
            }

            // 5. Default value jika ada
            if ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
                continue;
            }

            $args[] = null;
        }

        return $args;
    }

    private static function sendResponse(mixed $response, int $statusCode = 200): void
    {
        if ($response instanceof Response) {
            $response->send();
            return;
        }

        if ($response === null) {
            http_response_code($statusCode);
            return;
        }

        if (is_array($response) || $response instanceof JsonSerializable || $response instanceof Model) {
            Response::json($response, $statusCode)->send();
            return;
        }

        (new Response($response, $statusCode))->send();
    }

    /**
     * Mengambil daftar seluruh route yang terdaftar (untuk perintah CLI route:list).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getRoutes(): array
    {
        return self::$routes;
    }

    /**
     * Mendaftarkan handler custom ketika tidak ada route yang cocok (404).
     * Contoh: Route::fallback(fn(Request $req) => Response::error('Endpoint tidak ada', 404));
     */
    public static function fallback(Closure $callback): void
    {
        self::$fallback = $callback;
    }
}
