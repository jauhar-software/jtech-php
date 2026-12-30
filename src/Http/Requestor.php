<?php

declare(strict_types=1);

namespace Jtech\Http;

use BadMethodCallException;
use CURLFile;
use RuntimeException;

/**
 * @method static self baseUrl(string $url)
 * @method static self withHeaders(array $headers)
 * @method static self withHeader(string $key, string $value)
 * @method static self withToken(string $token, string $type = 'Bearer')
 * @method static self withBasicAuth(string $username, string $password)
 * @method static self withQuery(array $query)
 * @method static self asJson()
 * @method static self asForm()
 * @method static self asMultipart()
 * @method static self timeout(int $seconds, int $connectTimeout = 10)
 * @method static self verifySsl(bool $verify = true)
 * @method static self retry(int $times, int $delayMs = 200)
 * @method static self withOptions(array $options)
 * @method static RequestorResponse get(string $url, array $query = [])
 * @method static RequestorResponse post(string $url, array|string $data = [])
 * @method static RequestorResponse put(string $url, array|string $data = [])
 * @method static RequestorResponse patch(string $url, array|string $data = [])
 * @method static RequestorResponse delete(string $url, array|string $data = [])
 * @method static RequestorResponse send(string $method, string $url, array $options = [])
 */
class Requestor
{
    private string $baseUrl = '';
    private array $headers = [];
    private array $query = [];
    private array $curlOptions = [];
    private string $bodyType = 'json';
    private int $timeout = 30;
    private int $connectTimeout = 10;
    private bool $verifySsl = true;
    private int $retryTimes = 0;
    private int $retryDelayMs = 200;

    public static function make(?string $baseUrl = null): self
    {
        $instance = new self();
        if ($baseUrl !== null) {
            $instance->_baseUrl($baseUrl);
        }
        return $instance;
    }

    public function __call(string $method, array $arguments): mixed
    {
        $internal = '_' . $method;
        if (method_exists($this, $internal)) {
            return $this->{$internal}(...$arguments);
        }

        throw new BadMethodCallException("Method '{$method}' tidak ditemukan di " . static::class);
    }

    public static function __callStatic(string $method, array $arguments): mixed
    {
        return (new static())->__call($method, $arguments);
    }

    // ---------------------------------------------------------
    // Builder Methods (protected dengan prefix '_')
    // ---------------------------------------------------------

    protected function _baseUrl(string $url): self
    {
        $this->baseUrl = rtrim($url, '/');
        return $this;
    }

    protected function _withHeaders(array $headers): self
    {
        foreach ($headers as $key => $value) {
            $this->headers[$key] = $value;
        }
        return $this;
    }

    protected function _withHeader(string $key, string $value): self
    {
        $this->headers[$key] = $value;
        return $this;
    }

    protected function _withToken(string $token, string $type = 'Bearer'): self
    {
        $this->headers['Authorization'] = "{$type} {$token}";
        return $this;
    }

    protected function _withBasicAuth(string $username, string $password): self
    {
        $this->curlOptions[CURLOPT_USERPWD] = "{$username}:{$password}";
        return $this;
    }

    protected function _withQuery(array $query): self
    {
        $this->query = array_merge($this->query, $query);
        return $this;
    }

    protected function _asJson(): self
    {
        $this->bodyType = 'json';
        return $this;
    }

    protected function _asForm(): self
    {
        $this->bodyType = 'form';
        return $this;
    }

    protected function _asMultipart(): self
    {
        $this->bodyType = 'multipart';
        return $this;
    }

    protected function _timeout(int $seconds, int $connectTimeout = 10): self
    {
        $this->timeout = $seconds;
        $this->connectTimeout = $connectTimeout;
        return $this;
    }

    protected function _verifySsl(bool $verify = true): self
    {
        $this->verifySsl = $verify;
        return $this;
    }

    protected function _retry(int $times, int $delayMs = 200): self
    {
        $this->retryTimes = max(0, $times);
        $this->retryDelayMs = max(0, $delayMs);
        return $this;
    }

    protected function _withOptions(array $options): self
    {
        foreach ($options as $key => $value) {
            $this->curlOptions[$key] = $value;
        }
        return $this;
    }

    // ---------------------------------------------------------
    // HTTP Verb Methods
    // ---------------------------------------------------------

    protected function _get(string $url, array $query = []): RequestorResponse
    {
        return $this->_send('GET', $url, ['query' => $query]);
    }

    protected function _post(string $url, array|string $data = []): RequestorResponse
    {
        return $this->_send('POST', $url, ['body' => $data]);
    }

    protected function _put(string $url, array|string $data = []): RequestorResponse
    {
        return $this->_send('PUT', $url, ['body' => $data]);
    }

    protected function _patch(string $url, array|string $data = []): RequestorResponse
    {
        return $this->_send('PATCH', $url, ['body' => $data]);
    }

    protected function _delete(string $url, array|string $data = []): RequestorResponse
    {
        return $this->_send('DELETE', $url, ['body' => $data]);
    }

    protected function _send(string $method, string $url, array $options = []): RequestorResponse
    {
        $method = strtoupper($method);
        $fullUrl = $this->buildUrl($url, $options['query'] ?? []);
        $headers = array_merge($this->headers, $options['headers'] ?? []);
        $body = $options['body'] ?? null;

        $attempt = 0;
        do {
            $response = $this->executeCurl($method, $fullUrl, $headers, $body);
            $attempt++;

            $shouldRetry = $attempt <= $this->retryTimes
                && ($response->error() !== null || $response->status() >= 500);

            if ($shouldRetry && $this->retryDelayMs > 0) {
                usleep($this->retryDelayMs * 1000);
            }
        } while ($shouldRetry);

        return $response;
    }

    private function executeCurl(string $method, string $url, array $headers, mixed $body): RequestorResponse
    {
        $ch = curl_init();
        if ($ch === false) {
            throw new RuntimeException('Gagal menginisialisasi cURL.');
        }

        $responseHeaders = [];
        $curlOpts = [
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
            CURLOPT_HEADERFUNCTION => function ($ch, string $headerLine) use (&$responseHeaders): int {
                $len = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $name = strtolower(trim($parts[0]));
                    $responseHeaders[$name] = trim($parts[1]);
                }
                return $len;
            },
        ];

        if ($body !== null && $method !== 'GET' && $method !== 'HEAD') {
            if (is_string($body)) {
                $curlOpts[CURLOPT_POSTFIELDS] = $body;
            } elseif (is_array($body)) {
                if ($this->bodyType === 'json') {
                    $headers['Content-Type'] ??= 'application/json';
                    $curlOpts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } elseif ($this->bodyType === 'form') {
                    $headers['Content-Type'] ??= 'application/x-www-form-urlencoded';
                    $curlOpts[CURLOPT_POSTFIELDS] = http_build_query($body);
                } elseif ($this->bodyType === 'multipart') {
                    $curlOpts[CURLOPT_POSTFIELDS] = $body;
                } else {
                    $curlOpts[CURLOPT_POSTFIELDS] = $body;
                }
            }
        }

        if (!empty($headers)) {
            $formattedHeaders = [];
            foreach ($headers as $k => $v) {
                $formattedHeaders[] = is_int($k) ? $v : "{$k}: {$v}";
            }
            $curlOpts[CURLOPT_HTTPHEADER] = $formattedHeaders;
        }

        foreach ($this->curlOptions as $optKey => $optVal) {
            $curlOpts[$optKey] = $optVal;
        }

        curl_setopt_array($ch, $curlOpts);

        $rawBody = curl_exec($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErrNo = curl_errno($ch);
        $curlError = $curlErrNo !== 0 ? curl_error($ch) : null;

        curl_close($ch);

        return new RequestorResponse(
            status: $statusCode,
            body: is_string($rawBody) ? $rawBody : '',
            headers: $responseHeaders,
            error: $curlError
        );
    }

    private function buildUrl(string $url, array $extraQuery): string
    {
        $isAbsolute = str_starts_with($url, 'http://') || str_starts_with($url, 'https://');
        $fullUrl = $isAbsolute
            ? $url
            : ($this->baseUrl !== '' ? $this->baseUrl . '/' . ltrim($url, '/') : $url);

        $mergedQuery = array_merge($this->query, $extraQuery);
        if (!empty($mergedQuery)) {
            $separator = str_contains($fullUrl, '?') ? '&' : '?';
            $fullUrl .= $separator . http_build_query($mergedQuery);
        }

        return $fullUrl;
    }

    public static function file(string $path, ?string $mimeType = null, ?string $postName = null): CURLFile
    {
        return new CURLFile($path, $mimeType ?? '', $postName ?? basename($path));
    }
}

class RequestorResponse
{
    public function __construct(
        private int $status,
        private string $body,
        private array $headers = [],
        private ?string $error = null
    ) {}

    public function status(): int
    {
        return $this->status;
    }

    public function ok(): bool
    {
        return $this->error === null && $this->status >= 200 && $this->status < 300;
    }

    public function failed(): bool
    {
        return !$this->ok();
    }

    public function body(): string
    {
        return $this->body;
    }

    public function json(?string $key = null, mixed $default = null): mixed
    {
        $decoded = json_decode($this->body, true);
        if (!is_array($decoded)) {
            return $key === null ? null : $default;
        }
        return $key === null ? $decoded : ($decoded[$key] ?? $default);
    }

    public function headers(): array
    {
        return $this->headers;
    }

    public function header(string $key, ?string $default = null): ?string
    {
        return $this->headers[strtolower($key)] ?? $default;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    /**
     * Melempar exception jika request gagal (status >= 400 atau cURL error).
     */
    public function throw(): self
    {
        if ($this->failed()) {
            $msg = $this->error ?? "HTTP Request gagal dengan status {$this->status}: {$this->body}";
            throw new RuntimeException($msg, $this->status);
        }
        return $this;
    }
}
