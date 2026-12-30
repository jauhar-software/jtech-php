<?php

declare(strict_types=1);

namespace Jtech\Auth;

use Jtech\Support\Env;
use RuntimeException;

class Jwt
{
    /**
     * Membuat token JWT baru (algoritma HS256).
     *
     * @param array<string, mixed> $payload Data klaim (contoh: ['sub' => 1, 'role' => 'admin'])
     * @param int $ttlSeconds Masa berlaku token dalam detik (default 24 jam)
     */
    public static function encode(array $payload, int $ttlSeconds = 86400, ?string $secret = null): string
    {
        $secret = $secret ?? self::getSecret();
        $now = time();

        $header = ['typ' => 'JWT', 'alg' => 'HS256'];
        $claims = array_merge([
            'iat' => $now,
            'exp' => $now + $ttlSeconds,
        ], $payload);

        $base64Header = self::base64UrlEncode((string) json_encode($header));
        $base64Payload = self::base64UrlEncode((string) json_encode($claims));

        $signature = hash_hmac('sha256', "{$base64Header}.{$base64Payload}", $secret, true);
        $base64Signature = self::base64UrlEncode($signature);

        return "{$base64Header}.{$base64Payload}.{$base64Signature}";
    }

    /**
     * Memverifikasi dan men-decode token JWT.
     * Mengembalikan array payload jika valid, atau melempar RuntimeException jika gagal/expired.
     *
     * @return array<string, mixed>
     */
    public static function decode(string $token, ?string $secret = null): array
    {
        $secret = $secret ?? self::getSecret();
        $parts = explode('.', $token);

        if (count($parts) !== 3) {
            throw new RuntimeException('Format token JWT tidak valid.');
        }

        [$base64Header, $base64Payload, $base64Signature] = $parts;

        $expectedSig = self::base64UrlEncode(
            hash_hmac('sha256', "{$base64Header}.{$base64Payload}", $secret, true)
        );

        if (!hash_equals($expectedSig, $base64Signature)) {
            throw new RuntimeException('Signature token JWT tidak valid.');
        }

        $payload = json_decode(self::base64UrlDecode($base64Payload), true);
        if (!is_array($payload)) {
            throw new RuntimeException('Payload token JWT rusak.');
        }

        if (isset($payload['exp']) && time() >= (int) $payload['exp']) {
            throw new RuntimeException('Token JWT sudah kedaluwarsa.');
        }

        return $payload;
    }

    private static function getSecret(): string
    {
        $secret = Env::get('JWT_SECRET') ?: Env::get('APP_KEY');
        if (!$secret) {
            throw new RuntimeException('JWT_SECRET atau APP_KEY belum dikonfigurasi di .env');
        }
        return (string) $secret;
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        return (string) base64_decode(strtr($data, '-_', '+/'));
    }
}
