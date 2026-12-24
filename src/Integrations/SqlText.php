<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

/**
 * Removes the SQL from the text of a database error. Laravel adds the SQL
 * with its bindings to the message of a QueryException, for example the email
 * and the password hash of a user (audit P1). Other exceptions copy this
 * message: a DeadlockException, a ViewException, or an exception of the app
 * that wraps the first one. A log record can have the same text.
 *
 * The message of the driver stays, and the scrubber filters the values in it.
 */
final class SqlText
{
    /**
     * Laravel 11 and later write " (Connection: mysql, SQL: ...)". Older
     * versions write " (SQL: ...)".
     */
    public static function cutMessage(string $text): string
    {
        if (! str_contains($text, 'SQL: ')) {
            return $text;
        }
        $cut = strpos($text, ' (SQL: ');
        $connection = strpos($text, ' (Connection: ');
        if ($connection !== false && ($cut === false || $connection < $cut) && strpos($text, ', SQL: ', $connection) !== false) {
            $cut = $connection;
        }

        return $cut === false ? $text : substr($text, 0, $cut);
    }

    /**
     * Cuts the message of a QueryException. The part always has the SQL, also
     * when the event keeps only the start of a long message.
     */
    public static function cutQueryException(string $message): string
    {
        $cut = strlen($message);
        foreach ([' (Connection: ', ' (SQL: '] as $marker) {
            $position = strpos($message, $marker);
            $cut = min($cut, $position === false ? $cut : $position);
        }

        return substr($message, 0, $cut);
    }
}
