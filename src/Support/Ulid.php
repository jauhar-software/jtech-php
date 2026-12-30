<?php

declare(strict_types=1);

namespace Jtech\Support;

class Ulid
{
    private const ENCODING_CHARS = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    private const TIME_LENGTH = 10;
    private const RANDOM_LENGTH = 16;

    /**
     * Generate ULID baru (26 karakter, sortable berdasarkan timestamp milidetik).
     */
    public static function generate(?int $milliseconds = null): string
    {
        $time = $milliseconds ?? (int) floor(microtime(true) * 1000);
        $timeChars = '';

        // Encode 48-bit timestamp ke 10 karakter Crockford Base32
        for ($i = self::TIME_LENGTH - 1; $i >= 0; $i--) {
            $mod = $time % 32;
            $timeChars = self::ENCODING_CHARS[$mod] . $timeChars;
            $time = (int) floor($time / 32);
        }

        // Encode 80-bit randomness ke 16 karakter Crockford Base32
        $randomBytes = random_bytes(10);
        $randChars = '';
        $buffer = 0;
        $bits = 0;

        for ($i = 0; $i < 10; $i++) {
            $buffer = ($buffer << 8) | ord($randomBytes[$i]);
            $bits += 8;

            while ($bits >= 5) {
                $bits -= 5;
                $randChars .= self::ENCODING_CHARS[($buffer >> $bits) & 31];
            }
        }

        return $timeChars . substr($randChars, 0, self::RANDOM_LENGTH);
    }

    /**
     * Validasi apakah string adalah format ULID yang valid.
     */
    public static function isValid(string $value): bool
    {
        return (bool) preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/i', $value);
    }
}
