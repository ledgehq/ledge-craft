<?php

declare(strict_types=1);

namespace ledgehq\craftledge\mail;

/**
 * Pure-PHP ULID: 48 bits of milliseconds and 80 random bits in Crockford
 * base32, 26 characters. Craft 4 doesn't ship `symfony/uid`, so the plugin
 * carries its own.
 */
final class Ulid
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public static function generate(?float $time = null): string
    {
        $milliseconds = max(0, (int)floor(($time ?? microtime(true)) * 1000));
        $timePart = '';

        for ($i = 0; $i < 10; $i++) {
            $timePart = self::ALPHABET[$milliseconds % 32] . $timePart;
            $milliseconds = intdiv($milliseconds, 32);
        }

        $randomPart = '';
        $buffer = 0;
        $bits = 0;

        foreach (str_split(random_bytes(10)) as $byte) {
            $buffer = ($buffer << 8) | ord($byte);
            $bits += 8;

            while ($bits >= 5) {
                $bits -= 5;
                $randomPart .= self::ALPHABET[($buffer >> $bits) & 31];
            }

            $buffer &= (1 << $bits) - 1;
        }

        return $timePart . $randomPart;
    }

    public static function isValid(string $value): bool
    {
        return preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $value) === 1;
    }
}
