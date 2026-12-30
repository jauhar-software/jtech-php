<?php

declare(strict_types=1);

namespace Jtech\Middleware;

use App\Models\User;
use Closure;
use Jtech\Auth\Jwt;
use Jtech\Http\Request;
use Jtech\Http\Response;
use Throwable;

class JwtAuthMiddleware
{
    public function handle(Request $request, Closure $next): mixed
    {
        $token = $request->bearerToken();

        if (!$token) {
            return Response::error('Unauthorized: Bearer token tidak ditemukan.', 401);
        }

        try {
            $payload = Jwt::decode($token);
            // Simpan payload JWT ke $_SERVER['JWT_PAYLOAD'] agar mudah diakses di controller
            $_SERVER['JWT_PAYLOAD'] = $payload;

            $userId = $payload['id'] ?? $payload['sub'] ?? null;
            $user = $userId !== null ? User::where('id', $userId)->first() : null;

            if (!$user) {
                return Response::error('Unauthorized: Kredensial tidak sah.', 401);
            }

            $isActive = method_exists($user, 'isActive')
                ? $user->isActive()
                : (bool) ($user->is_active ?? true);
            if (!$isActive) {
                return Response::error('Unauthorized: Kredensial tidak sah.', 401);
            }

            $request->setUserResolver($user);
        } catch (Throwable) {
            return Response::error('Unauthorized', 401);
        }

        return $next($request);
    }
}
