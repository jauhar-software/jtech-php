<?php

declare(strict_types=1);

namespace Jtech\Tests;

use Jtech\Http\Response;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase
{
    public function testSuccessEnvelope(): void
    {
        $response = Response::success(['id' => 1], 'OK');
        $data = $response->data();

        self::assertSame(200, $response->status());
        self::assertTrue($data['success']);
        self::assertSame('OK', $data['message']);
    }

    public function testPaginateResponseMeta(): void
    {
        $response = Response::paginateResponse([
            'data' => [['id' => 1], ['id' => 2]],
            'total' => 50,
            'per_page' => 2,
            'current_page' => 1,
        ]);
        $data = $response->data();

        self::assertSame(25, $data['meta']['last_page']);
        self::assertSame(2, $data['meta']['to']);
    }
}
