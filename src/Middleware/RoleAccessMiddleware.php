<?php

declare(strict_types=1);

namespace Jtech\Middleware;

use Closure;
use Jtech\Http\Request;
use Jtech\Http\Response;

class RoleAccessMiddleware
{
    /**
     * Batasi akses berdasarkan kolom `role` pada user yang terautentikasi.
     * Pakai sebelum middleware ini middleware `auth` (atau yang mengisi $request->user()).
     *
     * Contoh di route: 'role:admin' atau 'role:admin|manager'.
     */
    public function handle(
        Request $request,
        Closure $next,
        string|int|null $role = null,
    ): mixed {
        $user = $request->user();

        if (!$user) {
            return Response::error('Unauthenticated', 401);
        }

        $allowed = ($role === null || $role === '')
            ? []
            : explode('|', (string) $role);

        $userRole = is_object($user) ? ($user->role ?? null) : null;

        if (!in_array($userRole, $allowed, true)) {
            return Response::error('Anda tidak memiliki hak akses!', 403);
        }

        return $next($request);
    }
}
