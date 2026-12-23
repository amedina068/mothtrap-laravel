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
    /** Laravel 11 and later write " (Connection: mysql, SQL: ...)". Older versions write " (SQL: ...)". */
    private const MARKER = '/ \((?:Connection: .{0,1000}?, )?SQL: /s';

    public static function cutMessage(string $text): string
    {
        if (! str_contains($text, 'SQL: ')) {
            return $text;
        }

        return preg_match(self::MARKER, $text, $match, PREG_OFFSET_CAPTURE) === 1
            ? substr($text, 0, $match[0][1])
            : $text;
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

    /**
     * Cuts each string of a value. It does not read objects.
     */
    public static function cut(mixed $value, int $depth = 6): mixed
    {
        if (is_string($value)) {
            return self::cutMessage($value);
        }
        if (is_array($value) && $depth > 0) {
            foreach ($value as $key => $item) {
                if (is_string($item) || is_array($item)) {
                    $value[$key] = self::cut($item, $depth - 1);
                }
            }
        }

        return $value;
    }
}
