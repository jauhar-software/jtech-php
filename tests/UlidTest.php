<?php

declare(strict_types=1);

namespace Jtech\Tests;

use Jtech\Support\Ulid;
use PHPUnit\Framework\TestCase;

final class UlidTest extends TestCase
{
    public function testGenerateProducesValidUlid(): void
    {
        $ulid = Ulid::generate();

        self::assertSame(26, strlen($ulid));
        self::assertTrue(Ulid::isValid($ulid));
    }

    public function testGenerateIsUnique(): void
    {
        self::assertNotSame(Ulid::generate(), Ulid::generate());
    }

    public function testInvalidUlidIsRejected(): void
    {
        self::assertFalse(Ulid::isValid('bukan-ulid!'));
    }
}
