<?php

declare(strict_types=1);

namespace Jtech\Tests;

use Jtech\Auth\Jwt;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class JwtTest extends TestCase
{
    public function testEncodeDecodeRoundtrip(): void
    {
        $token = Jwt::encode(['id' => 'abc'], 3600, 'test-secret-that-is-long-enough');
        $payload = Jwt::decode($token, 'test-secret-that-is-long-enough');

        self::assertSame('abc', $payload['id']);
        self::assertArrayHasKey('exp', $payload);
    }

    public function testTamperedTokenIsRejected(): void
    {
        $token = Jwt::encode(['id' => 'abc'], 3600, 'test-secret-that-is-long-enough');

        $this->expectException(RuntimeException::class);
        Jwt::decode($token . 'x', 'test-secret-that-is-long-enough');
    }

    public function testWrongSecretIsRejected(): void
    {
        $token = Jwt::encode(['id' => 'abc'], 3600, 'test-secret-that-is-long-enough');

        $this->expectException(RuntimeException::class);
        Jwt::decode($token, 'another-secret-that-is-different');
    }

    public function testExpiredTokenIsRejected(): void
    {
        $token = Jwt::encode(['id' => 'abc'], -10, 'test-secret-that-is-long-enough');

        $this->expectException(RuntimeException::class);
        Jwt::decode($token, 'test-secret-that-is-long-enough');
    }
}
