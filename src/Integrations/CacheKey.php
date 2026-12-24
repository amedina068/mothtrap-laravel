<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Mothtrap\Scrubber;

/**
 * Removes private data from a cache key. With a cache session driver, the
 * key is the session id. The key of a rate limiter often has the IP address
 * of the user, or a hash of it, and a hash of an IP address is easy to
 * reverse.
 */
final class CacheKey
{
    /** A session id has 40 characters. The hashes md5, sha1 and sha256 have 32, 40 and 64. */
    private const TOKEN = '/(?<![A-Za-z0-9])(?:[A-Za-z0-9]{40}|(?=[A-Za-z]*[0-9])[A-Za-z0-9]{32,})(?![A-Za-z0-9])/';

    private const IPV4 = '/(?<![0-9.])[0-9]{1,3}(?:\.[0-9]{1,3}){3}(?![0-9]|\.[0-9])/';

    /**
     * Hexadecimal groups with two or more colons, and the letters after them.
     * The quantifiers never go back, so a long key costs little time.
     */
    private const COLONS = '/(?<![A-Za-z0-9])((?:[0-9A-Fa-f]*+:){2,}+[0-9A-Fa-f]*+)([A-Za-z0-9]*+)/';

    private const MAX_BYTES = 1024;

    public static function clean(string $key): string
    {
        if (strlen($key) > self::MAX_BYTES) {
            // The end of the cut key can be a part of a token or of an address.
            // The patterns do not find a part, so it goes away.
            $key = rtrim(rtrim(mb_strcut($key, 0, self::MAX_BYTES, 'UTF-8'), 'a..zA..Z0..9'), 'a..fA..F0..9:.') . '...';
        }
        $key = preg_replace(self::IPV4, Scrubber::FILTERED, $key);
        $key = $key === null ? null : preg_replace_callback(self::COLONS, self::address(...), $key);

        // PCRE returns null when it stops at one of its limits.
        return ($key === null ? null : preg_replace(self::TOKEN, Scrubber::FILTERED, $key)) ?? Scrubber::NOT_SCRUBBED;
    }

    /**
     * An IPv6 address has "::", or 7 or more colons. A time such as 12:30:45
     * has neither.
     *
     * @param  array<string>  $match
     */
    private static function address(array $match): string
    {
        [$all, $groups, $letters] = $match;
        if (! str_contains($groups, '::') && substr_count($groups, ':') < 7) {
            return $all;
        }
        // In "2001:db8::7:web", the last group is not a part of the address.
        $address = rtrim($letters === '' ? $groups : substr($groups, 0, (int) strrpos($groups, ':')), ':');

        return $address === '' ? $all : Scrubber::FILTERED . substr($all, strlen($address));
    }
}
