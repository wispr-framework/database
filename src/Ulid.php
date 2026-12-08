<?php

declare(strict_types=1);

namespace Wispr\Database;

/**
 * ULIDs: a 48-bit millisecond timestamp followed by 80 random bits, written in
 * Crockford base32 — 26 characters, lexicographically sortable, no dashes.
 *
 * The trade against a UUID is the same one as v4 versus v7, sharper: the time is
 * readable by anyone who sees the id. Use it for row identity, not for anything
 * that must not reveal when it was created.
 */
final class Ulid
{
    /** Crockford base32: no I, L, O or U, so it cannot be misread as a digit. */
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public static function generate(?int $timestampMs = null): string
    {
        $ms = $timestampMs ?? (int) floor(microtime(true) * 1000);

        if ($ms < 0 || $ms > 0xFFFFFFFFFFFF) {
            throw new \InvalidArgumentException('A ULID needs a millisecond timestamp that fits 48 bits.');
        }

        $time = '';

        for ($shift = 45; $shift >= 0; $shift -= 5) {
            $time .= self::ALPHABET[($ms >> $shift) & 0x1f];
        }

        $bits = '';

        foreach (str_split(substr(random_bytes(16), 0, 10)) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $random = '';

        for ($i = 0; $i < 16; $i++) {
            $random .= self::ALPHABET[(int) bindec(substr($bits, $i * 5, 5))];
        }

        return $time . $random;
    }
}
