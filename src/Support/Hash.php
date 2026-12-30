<?php

declare(strict_types=1);

namespace Jtech\Support;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class Hash
{
    private static ?string $secret = null;

    private const CIPHER = 'aes-256-gcm';
    private const TAG_LENGTH = 16;

    /**
     * Set secret key.
     */
    public static function setSecret(string $secret): void
    {
        if (strlen($secret) < 16) {
            throw new InvalidArgumentException(
                'Secret must contain at least 16 characters.'
            );
        }

        self::$secret = hash('sha256', $secret, true);
    }

    /**
     * Get secret key.
     */
    private static function secret(): string
    {
        if (self::$secret === null) {
            $secret = getenv('APP_HASH_SECRET');

            if (!$secret) {
                throw new RuntimeException(
                    'Hash secret has not been configured.'
                );
            }

            self::setSecret($secret);
        }

        return self::$secret;
    }

    /**
     * Encrypt data.
     */
    public static function make(mixed $value): string
    {
        $secret = self::secret();

        $iv = random_bytes(
            openssl_cipher_iv_length(self::CIPHER)
        );

        $tag = '';

        $payload = json_encode(
            ['version' => 1, 'data' => $value],
            JSON_THROW_ON_ERROR
        );

        $encrypted = openssl_encrypt(
            $payload,
            self::CIPHER,
            $secret,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LENGTH
        );

        if ($encrypted === false) {
            throw new RuntimeException('Encryption failed.');
        }

        return rtrim(strtr(base64_encode(
            $iv . $tag . $encrypted
        ), '+/', '-_'), '=');
    }

    /**
     * Decrypt data.
     */
    public static function get(string $hash): mixed
    {
        try {
            $decoded = base64_decode(
                strtr($hash, '-_', '+/'),
                true
            );

            if ($decoded === false) {
                throw new RuntimeException('Invalid hash.');
            }

            $ivLength = openssl_cipher_iv_length(self::CIPHER);

            if (strlen($decoded) < $ivLength + self::TAG_LENGTH + 1) {
                throw new RuntimeException('Invalid payload.');
            }

            $iv = substr($decoded, 0, $ivLength);
            $tag = substr($decoded, $ivLength, self::TAG_LENGTH);
            $encrypted = substr(
                $decoded,
                $ivLength + self::TAG_LENGTH
            );

            $decrypted = openssl_decrypt(
                $encrypted,
                self::CIPHER,
                self::secret(),
                OPENSSL_RAW_DATA,
                $iv,
                $tag
            );

            if ($decrypted === false) {
                throw new RuntimeException('Decryption failed.');
            }

            $payload = json_decode(
                $decrypted,
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            if (
                !is_array($payload) ||
                ($payload['version'] ?? null) !== 1 ||
                !array_key_exists('data', $payload)
            ) {
                throw new RuntimeException('Invalid payload.');
            }

            return $payload['data'];
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Unable to decrypt data.',
                previous: $e
            );
        }
    }

    /**
     * Verify encrypted data.
     */
    public static function verify(string $hash): bool
    {
        try {
            self::get($hash);
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Alias encrypt.
     */
    public static function encrypt(mixed $value): string
    {
        return self::make($value);
    }

    /**
     * Alias decrypt.
     */
    public static function decrypt(string $hash): mixed
    {
        return self::get($hash);
    }
}
