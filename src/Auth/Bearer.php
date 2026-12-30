<?php

declare(strict_types=1);

namespace Jtech\Auth;

use App\Models\User;
use Carbon\Carbon;
use Jtech\Support\Env;
use RuntimeException;
use Throwable;

class Bearer
{
    /**
     * Buat Bearer token untuk user.
     *
     * Format: signature:base64(user_id):salt. Signature dihitung dengan
     * HMAC memakai secret server (JWT_SECRET, fallback APP_KEY) — salt yang
     * ikut di token BUKAN kunci, jadi token tidak bisa dipalsukan hanya
     * dengan mengetahui user_id. Secret wajib dikonfigurasi di .env.
     *
     * Kontrak: token plaintext hanya boleh tampil sekali saat dibuat;
     * yang disimpan ke kolom api_tokens.token adalah hash('sha256', token).
     */
    public static function make(User $user): string
    {
        $salt = bin2hex(random_bytes(8));
        $signature = hash_hmac('sha256', $salt . ':' . $user->id, self::secret());
        $raw = $signature . ':' . base64_encode((string) $user->id) . ':' . $salt;

        return base64_encode($raw);
    }

    public static function verify(string $rawtoken): bool|User
    {
        $token = base64_decode($rawtoken, true);
        if ($token === false) {
            return false;
        }

        $separate = explode(':', $token);
        if (count($separate) !== 3) {
            return false;
        }

        [$signature, $encodedUserId, $salt] = $separate;
        $userId = base64_decode($encodedUserId, true);
        if ($userId === false || $userId === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $salt . ':' . $userId, self::secret());
        if (!hash_equals($expected, $signature)) {
            return false;
        }

        try {
            $user = User::with('apiToken')->find($userId);
        } catch (Throwable) {
            $user = User::find($userId);
        }

        if (!$user) {
            return false;
        }

        // Kolom is_active hanya ditolak bila memang ada di tabel & falsy,
        // supaya model tanpa kolom itu tetap bisa memakai Bearer.
        $isActiveRaw = method_exists($user, 'getRawAttribute')
            ? $user->getRawAttribute('is_active')
            : ($user->is_active ?? null);
        if ($isActiveRaw !== null && !$isActiveRaw) {
            return false;
        }

        $apiToken = null;
        try {
            $apiToken = $user->apiToken;
        } catch (Throwable) {
            $apiToken = null;
        }

        // Token Bearer di framework ini backed-by-DB: baris api_tokens wajib
        // ada dan hash-nya wajib cocok dengan token yang dikirim. Tanpa ini
        // logout tidak bisa memvalidkan token (HMAC-nya sendiri masih benar),
        // dan token lama tetap hidup setelah login ulang / logout.
        if (!$apiToken || empty($apiToken->token)) {
            return false;
        }
        if (!hash_equals((string) $apiToken->token, hash('sha256', $rawtoken))) {
            return false;
        }

        $expiresAt = $apiToken?->expires_at ?? null;

        $payload = [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email ?? null,
            'username' => $user->username ?? null,
            'role' => $user->role ?? null,
            'is_active' => $user->is_active ?? true,
            'api_token' => [
                'expires_at' => $expiresAt ? Carbon::parse($expiresAt)->toISOString() : null,
            ],
        ];

        return (new User())->hydrate($payload);
    }

    private static function secret(): string
    {
        $secret = Env::get('JWT_SECRET') ?: Env::get('APP_KEY');
        if (!$secret || strlen((string) $secret) < 16) {
            throw new RuntimeException('JWT_SECRET atau APP_KEY belum dikonfigurasi di .env (minimal 16 karakter).');
        }

        return (string) $secret;
    }
}
