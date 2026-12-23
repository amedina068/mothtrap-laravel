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

    /** Hexadecimal groups with "::", or with 7 or more colons. */
    private const IPV6 = '/(?<![A-Za-z0-9])(?=[0-9A-Fa-f:]*::|(?:[0-9A-Fa-f]*:){7})[0-9A-Fa-f:]*[0-9A-Fa-f](?![A-Za-z0-9])/';

    public static function clean(string $key): string
    {
        // preg_replace() returns null when the text is not valid for PCRE.
        return preg_replace([self::IPV4, self::IPV6, self::TOKEN], Scrubber::FILTERED, $key) ?? Scrubber::NOT_SCRUBBED;
    }
}
