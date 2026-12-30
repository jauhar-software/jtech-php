<?php

declare(strict_types=1);

namespace Jtech\Middleware;

use App\Models\User;
use Carbon\Carbon;
use Closure;
use Jtech\Auth\Bearer;
use Throwable;
use Jtech\Http\Request;
use Jtech\Http\Response;

class BearerAuthMiddleware
{
    public function handle(Request $request, Closure $next): mixed
    {
        $token = $request->bearerToken();

        if (!$token) {
            return Response::error('Unauthorized: Bearer token tidak ditemukan.', 401);
        }

        try {
            $user = Bearer::verify($token);
            if (!$user instanceof User) {
                return Response::error('Unauthorized', 401);
            }

            if (!$user->isActive()) {
                return Response::error('Unauthorized: Akun tidak memiliki hak akses', 401);
            }

            if (Carbon::parse($user->apiToken->expires_at)->lte(Carbon::now())) {
                return Response::error('Unauthorized: Token kedaluarsa!', 401);
            }
            $request->setUserResolver($user);
            $user->apiToken->update(['last_used_at' => Carbon::now()]);
        } catch (Throwable $e) {
            return Response::error('Unauthorized: ' . $e->getMessage(), 401);
        }

        return $next($request);
    }
}
