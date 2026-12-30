<?php

declare(strict_types=1);

namespace Jtech\Tests;

use Jtech\Http\Validator;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    public function testRequiredAndInRules(): void
    {
        $validator = Validator::make(
            ['role' => 'superadmin'],
            ['name' => 'required', 'role' => 'required|in:admin,user'],
        );

        self::assertTrue($validator->fails());
        self::assertArrayHasKey('name', $validator->errors());
        self::assertArrayHasKey('role', $validator->errors());
    }

    public function testValidDataPassesAndValidatedReturnsOnlyRuledKeys(): void
    {
        $validator = Validator::make(
            ['name' => 'Budi', 'role' => 'user', 'is_admin' => true],
            ['name' => 'required|string', 'role' => 'required|in:admin,user'],
        );

        self::assertFalse($validator->fails());
        self::assertSame(['name' => 'Budi', 'role' => 'user'], $validator->validated());
    }

    public function testMinRule(): void
    {
        $validator = Validator::make(['password' => 'short'], ['password' => 'required|min:8']);
        self::assertTrue($validator->fails());
    }
}
