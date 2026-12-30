<?php

declare(strict_types=1);

namespace Jtech\Http;

use JsonSerializable;

class Response
{
    private mixed $data;
    private int $status;
    private array $headers;
    private ?string $filePath = null;

    public function __construct(mixed $data = null, int $status = 200, array $headers = [])
    {
        $this->data = $data;
        $this->status = $status;
        $this->headers = $headers;
    }

    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        $headers['Content-Type'] = 'application/json; charset=utf-8';
        return new self($data, $status, $headers);
    }

    public static function success(mixed $data = null, string $message = 'Success', int $status = 200): self
    {
        return self::json([
            'success' => true,
            'message' => $message,
            'data'    => $data,
        ], $status);
    }

    public static function created(mixed $data = null, string $message = 'Created'): self
    {
        return self::success($data, $message, 201);
    }

    public static function error(string $message = 'Error', int $status = 400, mixed $errors = null): self
    {
        $payload = [
            'success' => false,
            'message' => $message,
        ];
        if ($errors !== null) {
            $payload['errors'] = $errors;
        }
        return self::json($payload, $status);
    }

    public static function noContent(): self
    {
        return new self(null, 204);
    }

    /**
     * Response file biner dengan dukungan Range (streaming per chunk).
     * Header Content-Type/Disposition/Content-Length diisi pemanggil bila perlu;
     * bila tidak, Content-Length & Accept-Ranges ditambahkan otomatis.
     */
    public static function file(string $path, int $status = 200, array $headers = []): self
    {
        $response = new self(null, $status, $headers);
        $response->filePath = $path;
        return $response;
    }

    public function status(): int
    {
        return $this->status;
    }

    /** Body response mentah (array envelope untuk Response::json/success). */
    public function data(): mixed
    {
        return $this->data;
    }

    public function header(string $key, string $value): self
    {
        $this->headers[$key] = $value;
        return $this;
    }

    public function send(): void
    {
        if ($this->filePath !== null && is_file($this->filePath)) {
            $this->sendFile();
            return;
        }

        http_response_code($this->status);

        foreach ($this->headers as $key => $value) {
            header("{$key}: {$value}");
        }

        if ($this->status === 204 || $this->data === null) {
            return;
        }

        if (is_array($this->data) || $this->data instanceof JsonSerializable) {
            if (!isset($this->headers['Content-Type'])) {
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode($this->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return;
        }

        echo (string) $this->data;
    }

    /** Stream file ke output dengan dukungan satu rentang Range (bytes=start-end). */
    private function sendFile(): void
    {
        $path = (string) $this->filePath;
        $size = (int) filesize($path);
        $start = 0;
        $length = $size;
        $status = $this->status;

        $range = $_SERVER['HTTP_RANGE'] ?? '';
        if (is_string($range) && preg_match('/bytes=(\d*)-(\d*)/', $range, $m)) {
            if ($m[1] !== '') {
                $start = (int) $m[1];
            }
            if ($m[2] !== '') {
                $length = min($size, (int) $m[2] + 1) - $start;
            } else {
                $length = $size - $start;
            }
            if ($start >= $size || $length < 0) {
                http_response_code(416);
                header('Content-Range: bytes */' . $size);
                return;
            }
            $status = 206;
        }

        http_response_code($status);
        foreach ($this->headers as $key => $value) {
            header("{$key}: {$value}");
        }
        if (!isset($this->headers['Content-Length'])) {
            header('Content-Length: ' . $length);
        }
        header('Accept-Ranges: bytes');
        if ($status === 206) {
            header('Content-Range: bytes ' . $start . '-' . ($start + $length - 1) . '/' . $size);
        }

        $fh = fopen($path, 'rb');
        if ($fh === false) {
            return;
        }
        if ($start > 0) {
            fseek($fh, $start);
        }
        $remaining = $length;
        while ($remaining > 0 && !feof($fh)) {
            $chunk = fread($fh, (int) min(1024 * 1024, $remaining));
            if ($chunk === false || $chunk === '') {
                break;
            }
            echo $chunk;
            $remaining -= strlen($chunk);
            if (ob_get_level() > 0) {
                ob_flush();
            }
            flush();
        }
        fclose($fh);
    }
    /**
     * Format response JSON standar khusus hasil pagination.
     * Menerima array hasil QueryBuilder::paginate() atau array data biasa.
     *
     * @param array<string, mixed> $paginator
     */
    public static function paginateResponse(
        array $paginator,
        string $message = 'Success',
        int $status = 200
    ): self {
        // Ambil item data (mendukung struktur {data, current_page, per_page, total, last_page})
        $items = $paginator['data'] ?? [];

        // Convert objek Model di dalam array menjadi toArray() jika belum terkonversi
        if (is_array($items)) {
            $items = array_map(
                fn($item) => $item instanceof \JsonSerializable
                    ? $item->jsonSerialize()
                    : (is_object($item) && method_exists($item, 'toArray') ? $item->toArray() : $item),
                $items
            );
        }

        $total       = (int) ($paginator['total'] ?? count($items));
        $perPage     = (int) ($paginator['per_page'] ?? 15);
        $currentPage = (int) ($paginator['current_page'] ?? 1);
        $lastPage    = (int) ($paginator['last_page'] ?? max(1, (int) ceil($total / max(1, $perPage))));

        return self::json([
            'success' => true,
            'message' => $message,
            'data'    => array_values($items),
            'meta'    => [
                'current_page' => $currentPage,
                'per_page'     => $perPage,
                'total'        => $total,
                'last_page'    => $lastPage,
                'from'         => $total > 0 ? (($currentPage - 1) * $perPage) + 1 : 0,
                'to'           => $total > 0 ? min($currentPage * $perPage, $total) : 0,
            ],
        ], $status);
    }
}
