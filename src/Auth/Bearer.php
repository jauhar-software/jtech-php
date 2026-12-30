<?php

declare(strict_types=1);

namespace Jtech\Auth;

use App\Models\User;
use Carbon\Carbon;

class Bearer
{
    /**
     * 
     * @param User $user
     * @return void
     */
    public static function make(User $user)
    {
        $salt = substr(md5(uniqid(bin2hex(random_bytes(8)), true)), 0, 8);

        $payload = hash_hmac('sha256', $user->id, $salt);
        $raw = $payload . ":" . base64_encode($user->id) . ":" . $salt;
        return base64_encode($raw);
    }

    public static function verify(string $rawtoken): bool|User
    {
        $token = base64_decode($rawtoken);
        $separate = explode(":", $token);
        if (count($separate) !== 3) {
            return false;
        }
        $payload = base64_decode($separate[1]);
        $signature = hash_hmac("sha256", $payload, $separate[2]);
        if (!hash_equals($separate[0], $signature)) {
            return false;
        }

        $user = User::with('apiToken')->find($payload);
        if (!$user) {
            return false;
        }

        if (!$user->is_active) {
            return false;
        }
        $payload = [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'role' => $user->role,
            'is_active' => $user->is_active,
            'api_token' => [
                'expires_at' => Carbon::parse($user->apiToken->expires_at)->toISOString()
            ]
        ];

        return (new User)->hydrate($payload);
    }
}
