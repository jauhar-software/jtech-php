<?php

declare(strict_types=1);

namespace Jtech\Http;

use App\Models\User;
use Jtech\Support\Str;

class Request
{
    private string $method;
    private string $path;
    private array $query;
    private array $post;
    private array $json;
    private array $headers;
    private array $files;
    private array $routeParams;
    private ?User $user = null;

    private array $validated = [];

    public function __construct(array $routeParams = [])
    {
        $this->method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $rawUri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = '/' . trim((string) parse_url($rawUri, PHP_URL_PATH), '/');
        $this->path = $path === '/' ? '/' : rtrim($path, '/');

        $this->query = $_GET;
        $this->post = $_POST;
        $this->files = $_FILES;
        $this->routeParams = $routeParams;
        $this->headers = $this->extractHeaders();
        $this->json = $this->parseJsonBody();
    }

    /** @var self|null Menyimpan instance Request aktif saat ini */
    private static ?self $current = null;

    public static function setInstance(self $request): void
    {
        self::$current = $request;
    }

    public static function instance(): self
    {
        if (self::$current === null) {
            self::$current = new self();
        }

        return self::$current;
    }

    public function method(): string
    {
        return $this->method;
    }


    public function path(): string
    {
        return $this->path;
    }

    /**
     * Mengambil gabungan semua input (JSON body + POST + Query string).
     */
    public function all(): array
    {
        return array_merge($this->query, $this->post, $this->json);
    }

    public function input(string $key, mixed $default = null): mixed
    {
        $all = $this->all();
        return $all[$key] ?? $default;
    }

    public function only(array $keys): array
    {
        $all = $this->all();
        $result = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $all)) {
                $result[$key] = $all[$key];
            }
        }
        return $result;
    }

    public function param(string $key, mixed $default = null): mixed
    {
        return $this->routeParams[$key] ?? $default;
    }

    public function header(string $key, ?string $default = null): ?string
    {
        $normalized = strtolower($key);
        foreach ($this->headers as $name => $value) {
            if (strtolower($name) === $normalized) {
                return (string) $value;
            }
        }
        return $default;
    }

    public function bearerToken(): ?string
    {
        $header = $this->header('Authorization', '');
        if ($header && str_starts_with($header, 'Bearer ')) {
            return trim(substr($header, 7));
        }
        return null;
    }

    public function file(string $key): ?array
    {
        return $this->files[$key] ?? null;
    }

    public function setRouteParams(array $params): void
    {
        $this->routeParams = $params;
    }

    private function extractHeaders(): array
    {
        if (function_exists('getallheaders')) {
            return getallheaders() ?: [];
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))));
                $headers[$name] = $value;
            }
        }
        return $headers;
    }

    private function parseJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if (!$raw) {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    public function setUserResolver(?User $user)
    {
        $this->user = $user;
    }

    public function user()
    {
        if (empty($this->user)) {
            return null;
        }
        return $this->user;
    }

    public function getApiToken(string $providerSlug, string $apiTokenSlug, string $query = 'all')
    {
        if (empty($this->user)) {
            return null;
        }
        $token = collect($this->user->load(['providers.api_key_provider'])->providers);
        $token = $token->where('slug', Str::slug($providerSlug))->first();
        $token = collect($token->api_key_provider)->where('api_key_type_slug', Str::slug($apiTokenSlug))->first();
        if (!$token) {
            return null;
        }
        return match ($query) {
            'token' => $token->token_value,
            'slug' => $token->api_key_type_slug,
            'id' => $token->id,
            'name' => $token->api_key_type,
            default => [
                'id' => $token->id,
                'name' => $token->api_key_type,
                'slug' => $token->api_key_type_slug,
                'value' => $token->token_value,
            ]
        };
    }

    public function getProviderApiBaseUrl(string $name)
    {
        if (empty($this->user)) {
            return null;
        }
        $providers = collect($this->user->load(['providers'])->providers);
        $providers = $providers->where('slug', $name)->first();
        if (empty($providers)) {
            return null;
        }
        return $providers->base_url;
    }

    /**
     * Mengambil nilai dari query string ($_GET) saja.
     * Jika $key null, mengembalikan semua query string.
     */
    public function query(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->query;
        }

        return $this->query[$key] ?? $default;
    }

    /**
     * Mengecek apakah satu atau lebih key ada di dalam input request
     * (tetap bernilai true meskipun nilainya string kosong "" atau null).
     */
    public function has(string|array $keys): bool
    {
        $keys = is_array($keys) ? $keys : func_get_args();
        $all = $this->all();

        foreach ($keys as $key) {
            if (!array_key_exists($key, $all)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Mengecek apakah satu atau lebih key ada di request DAN tidak kosong
     * (bukan null, bukan string kosong/spasi, bukan array kosong).
     */
    public function filled(string|array $keys): bool
    {
        $keys = is_array($keys) ? $keys : func_get_args();
        $all = $this->all();

        foreach ($keys as $key) {
            if (!array_key_exists($key, $all)) {
                return false;
            }

            $value = $all[$key];

            if ($value === null) {
                return false;
            }

            if (is_string($value) && trim($value) === '') {
                return false;
            }

            if (is_array($value) && empty($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Kebalikan dari has(): mengecek apakah key tidak ada di dalam input request.
     */
    public function missing(string|array $keys): bool
    {
        return !$this->has($keys);
    }

    public function validate(array $rules): array|Response
    {
        $validator = Validator::make($this->all(), $rules);
        if ($validator->fails()) {
            return Response::json(['errors' => $validator->errors()], 0);
        }
        $this->validated = $validator->validated();
        return $validator->validated();
    }

    public function validated(): array|null
    {
        if (empty($this->validated)) {
            return null;
        }
        return $this->validated;
    }
}
