<?php

declare(strict_types=1);

namespace Jtech\Support;

class Str
{
    /**
     * Mengubah string biasa menjadi URL-friendly slug.
     * Contoh: "API Provider Midtrans v2!" -> "api-provider-midtrans-v2"
     */
    public static function slug(string $title, string $separator = '-'): string
    {
        // Ubah karakter beraksen/Unicode ke ASCII jika iconv tersedia
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title);
            if ($converted !== false) {
                $title = $converted;
            }
        }

        // Ubah ke huruf kecil
        $title = strtolower($title);

        // Ubah separator lama ('_' atau '-') menjadi spasi agar seragam
        $title = str_replace(['_', '-'], ' ', $title);

        // Hapus semua karakter selain huruf, angka, dan spasi
        $title = (string) preg_replace('/[^a-z0-9\s]+/', '', $title);

        // Ganti spasi (satu atau lebih) dengan separator
        $title = (string) preg_replace('/\s+/', $separator, trim($title));

        return $title;
    }

    /**
     * Bonus: generate string acak (untuk token / kode unik).
     */
    public static function random(int $length = 16): string
    {
        return substr(bin2hex(random_bytes((int) ceil($length / 2))), 0, $length);
    }

    /**
     * Bonus: memotong teks panjang untuk ringkasan/log.
     */
    public static function limit(string $value, int $limit = 100, string $end = '...'): string
    {
        if (mb_strlen($value) <= $limit) {
            return $value;
        }
        return rtrim(mb_substr($value, 0, $limit)) . $end;
    }
}
