<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * Small IPv4 helpers. Pure functions, no OPNsense dependencies.
 */
final class Ip4
{
    public static function isAddress(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    public static function toLong(string $ip): int
    {
        return ip2long($ip) & 0xFFFFFFFF;
    }

    public static function fromLong(int $long): string
    {
        return long2ip($long & 0xFFFFFFFF);
    }

    public static function mask(int $prefix): int
    {
        return $prefix === 0 ? 0 : (0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF;
    }

    /**
     * Parse "a.b.c.d/nn". Returns [network address, prefix] or null when invalid.
     * The address part must be the network address itself (no host bits set).
     */
    public static function parseCidr(string $cidr): ?array
    {
        if (!preg_match('/^(\d{1,3}(?:\.\d{1,3}){3})\/(\d{1,2})$/', trim($cidr), $m)) {
            return null;
        }
        $prefix = (int)$m[2];
        if (!self::isAddress($m[1]) || $prefix < 8 || $prefix > 30) {
            return null;
        }
        $long = self::toLong($m[1]);
        if (($long & self::mask($prefix)) !== $long) {
            return null;
        }
        return [$m[1], $prefix];
    }

    public static function network(string $ip, int $prefix): string
    {
        return self::fromLong(self::toLong($ip) & self::mask($prefix));
    }

    public static function broadcast(string $ip, int $prefix): string
    {
        return self::fromLong((self::toLong($ip) & self::mask($prefix)) | (~self::mask($prefix) & 0xFFFFFFFF));
    }

    public static function contains(string $net, int $prefix, string $ip): bool
    {
        return (self::toLong($ip) & self::mask($prefix)) === (self::toLong($net) & self::mask($prefix));
    }

    /**
     * Addresses and CIDRs as sorted, merged [first, last] ranges, so a lookup is a binary search
     * (threat lists hold up to hundreds of thousands of entries). Lines that are not IPv4 are skipped.
     * @return list<array{int, int}>
     */
    public static function ranges(array $cidrs): array
    {
        $r = [];
        foreach ($cidrs as $c) {
            // parseCidr() is for network settings (/8 to /30); list entries are any /0 to /32
            if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3})(?:\/(\d{1,2}))?$/', trim((string)$c), $m)
                && self::isAddress($m[1]) && ($bits = (int)($m[2] ?? 32)) <= 32) {
                $first = self::toLong($m[1]) & self::mask($bits);
                $r[] = [$first, $first + (1 << (32 - $bits)) - 1];
            }
        }
        sort($r);
        $merged = [];
        foreach ($r as [$a, $b]) {
            $last = count($merged) - 1;
            if ($last >= 0 && $a <= $merged[$last][1] + 1) {
                $merged[$last][1] = max($merged[$last][1], $b);
            } else {
                $merged[] = [$a, $b];
            }
        }
        return $merged;
    }

    /** @param list<array{int, int}> $ranges from ranges() */
    public static function inRanges(array $ranges, string $ip): bool
    {
        if (!self::isAddress($ip)) {
            return false;
        }
        $n = self::toLong($ip);
        [$lo, $hi] = [0, count($ranges) - 1];
        while ($lo <= $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($n < $ranges[$mid][0]) {
                $hi = $mid - 1;
            } elseif ($n > $ranges[$mid][1]) {
                $lo = $mid + 1;
            } else {
                return true;
            }
        }
        return false;
    }

    /** true when the address is inside the subnet and is neither network nor broadcast address */
    public static function isHost(string $net, int $prefix, string $ip): bool
    {
        return self::contains($net, $prefix, $ip)
            && $ip !== self::network($net, $prefix)
            && $ip !== self::broadcast($net, $prefix);
    }

    public static function overlaps(string $netA, int $prefixA, string $netB, int $prefixB): bool
    {
        $p = min($prefixA, $prefixB);
        return (self::toLong($netA) & self::mask($p)) === (self::toLong($netB) & self::mask($p));
    }

    /** address at offset from the network address, e.g. offset(10.0.0.0/24, 1) = 10.0.0.1 */
    public static function offset(string $net, int $offset): string
    {
        return self::fromLong(self::toLong($net) + $offset);
    }

    public static function size(int $prefix): int
    {
        return 1 << (32 - $prefix);
    }
}
