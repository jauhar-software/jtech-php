<?php

declare(strict_types=1);

namespace Jtech\Middleware;

use App\Models\User;
use Carbon\Carbon;
use Closure;
use Jtech\Auth\Bearer;
use Jtech\Http\Request;
use Jtech\Http\Response;
use Throwable;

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

            // Bearer::verify mengembalikan user hasil hydrate parsial;
            // reload baris penuh supaya controller menerima model utuh
            // (email, role, is_active terbaru), sama seperti JwtAuthMiddleware.
            $freshUser = User::find($user->id);
            if ($freshUser) {
                $user = $freshUser;
            }

            $isActive = method_exists($user, 'isActive')
                ? $user->isActive()
                : (bool) ($user->is_active ?? true);
            if (!$isActive) {
                return Response::error('Unauthorized: Akun tidak memiliki hak akses', 401);
            }

            $apiToken = $user->apiToken ?? null;
            $expiresAt = $apiToken?->expires_at ?? null;
            if ($expiresAt && Carbon::parse($expiresAt)->lte(Carbon::now())) {
                return Response::error('Unauthorized: Token kedaluarsa!', 401);
            }

            $request->setUserResolver($user);

            if ($apiToken) {
                try {
                    $apiToken->update(['last_used_at' => Carbon::now()]);
                } catch (Throwable) {
                    // Pencatatan last_used_at bersifat best-effort.
                }
            }
        } catch (Throwable) {
            return Response::error('Unauthorized', 401);
        }

        return $next($request);
    }
}
