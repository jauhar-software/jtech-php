<?php

declare(strict_types=1);

namespace Jtech\Middleware;

use Closure;
use Jtech\Exceptions\ValidationException;
use Jtech\Http\Request;
use Jtech\Http\Response;

class ValidationExceptionMiddleware
{
    public function handle(Request $request, Closure $next): mixed
    {
        try {
            return $next($request);
        } catch (ValidationException $e) {
            return Response::error(
                $e->getMessage(),
                422,
                $e->getErrors()
            );
        }
    }
}
