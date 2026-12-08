<?php

declare(strict_types=1);

namespace Wispr\Database;

/**
 * UUIDs, generated, never parsed: the package stores them, an application
 * compares them as strings.
 *
 * v7 is the one to reach for. It carries a millisecond timestamp in its first
 * 48 bits, so the values sort in insertion order — which matters the moment the
 * column is a primary key and the database keeps an index on it. v4 is random and
 * still available, for the cases where the time must not leak.
 */
final class Uuid
{
    public static function v4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return self::format($bytes);
    }

    /**
     * @param int|null $timestampMs fixed time, for the tests and for importers
     */
    public static function v7(?int $timestampMs = null): string
    {
        $ms = $timestampMs ?? (int) floor(microtime(true) * 1000);

        if ($ms < 0 || $ms > 0xFFFFFFFFFFFF) {
            throw new \InvalidArgumentException('A v7 UUID needs a millisecond timestamp that fits 48 bits.');
        }

        $rest = random_bytes(10);

        $bytes = substr(pack('J', $ms), 2)      // 48 bits of time
            . chr(0x70 | (ord($rest[0]) & 0x0f)) // version 7, 4 bits of rand_a
            . $rest[1]                           // 8 more bits of rand_a
            . chr(0x80 | (ord($rest[2]) & 0x3f)) // variant, 6 bits of rand_b
            . substr($rest, 3, 7);               // 56 bits of rand_b

        return self::format($bytes);
    }

    private static function format(string $bytes): string
    {
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
