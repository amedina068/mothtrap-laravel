<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Console;

/**
 * Gives the cause of an answer that is not good, and how to correct it.
 */
final class ServerAnswer
{
    /**
     * @param  string|null  $code  The error code of Mothtrap. An answer with no code comes from another server, for example a proxy.
     */
    public static function fix(?string $code, int $status): string
    {
        return match ($code) {
            'missing_key', 'malformed_key' => 'Set MOTHTRAP_KEY to the server key of the project. It starts with mts_, or with rbs_ for a key from before the rename.',
            'invalid_key' => 'Copy the current server key from the Keys page of the project.',
            'key_disabled' => 'Turn the key on in the Keys page, or use another key.',
            'key_in_query' => 'Remove the key from MOTHTRAP_URL. The SDK sends it in a header.',
            'server_key_in_browser' => 'A proxy added an Origin header. A server key cannot send from a browser.',
            'unknown_version' => 'The server is older than v0.4.0. Upgrade the server.',
            'rate_limited', 'spool_full', 'too_many_failures', 'busy' => 'Wait for the time in Retry-After, then try again.',
            'no_item_accepted' => 'The server refused each item. The item errors above give the cause.',
            default => self::fixStatus($status),
        };
    }

    /**
     * Joins the lines that the SDK wrote to its log. They have a prefix.
     *
     * @param  list<string>  $lines
     */
    public static function cause(array $lines): string
    {
        return str_replace('[mothtrap] ', '', implode(' ', $lines));
    }

    private static function fixStatus(int $status): string
    {
        return match (true) {
            $status < 300 => 'MOTHTRAP_URL is the address of another web server or of a login page. Set it to the address of the Mothtrap server.',
            $status < 400 => 'Set MOTHTRAP_URL to the address that gives no redirect, for example with https:// or with the correct host.',
            $status === 404 => 'The server is older than v0.4.0, or MOTHTRAP_URL is wrong.',
            $status === 401, $status === 403, $status === 407 => 'A proxy or a firewall stops the request. Let it accept POST requests to /api/ingest/v1/batch from this server.',
            $status === 429 => 'Wait for the time in Retry-After, then try again.',
            $status >= 500 => 'Read the log of the Mothtrap server and of its proxy.',
            default => 'Make sure that MOTHTRAP_URL is correct, then read the log of the Mothtrap server and of its proxy.',
        };
    }
}
