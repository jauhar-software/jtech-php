<?php

declare(strict_types=1);

namespace Jtech\Middleware;

use App\Models\User;
use Closure;
use Throwable;
use Jtech\Auth\Jwt;
use Jtech\Http\Request;
use Jtech\Http\Response;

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
            // Simpan payload JWT ke $_SERVER['JWT_USER'] agar mudah diakses di controller
            $_SERVER['JWT_PAYLOAD'] = $payload;

            $user = User::where('id', $payload['id'])->first();
            if (!$user && !$user->is_active) {
                return Response::error('Unauthorized: Kredensial tidak sah.', 401);
            }

            $request->setUserResolver($user);
        } catch (Throwable $e) {
            return Response::error('Unauthorized: ' . $e->getMessage(), 401);
        }

        return $next($request);
    }
}
