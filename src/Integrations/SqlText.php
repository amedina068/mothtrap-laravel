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
    private const MAX_SQL = 256 * 1024;

    /** A tag of PostgreSQL, for example body in "$body$". */
    private const TAG = '[a-z_\x80-\xff][\w\x80-\xff]*+';

    /**
     * If no column has the name "x", SQLite reads "x" as a text. So a text in
     * double quotes is a name only at the place of a table, or next to a dot.
     * The words "distinct from" match first, because a value comes after them.
     * A comment can be between the two words.
     */
    private const SQLITE_NAME = '\bdistinct(?:\s|/\*.*?\*/|--[^\n]*+)++from\b|(?:\b(?:from|join|into|update|table)\s++|\.)"(?:[^"]++|"")*+"|"(?:[^"]++|"")*+"(?=\.["`\[a-z_*\x80-\xff])';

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
     * Puts "?" in place of each text and number in the SQL, and removes the
     * comments. Laravel gives the SQL with placeholders, but a raw query can
     * have its values in the text.
     *
     * Each database reads quotes and comments in its own way. If the method
     * cannot know where a text ends, it returns null. Then the event has no SQL.
     */
    public static function withoutValues(string $sql, string $driver): ?string
    {
        // The comments and the names of each database. A name keeps its text.
        $rules = [
            'mysql' => ['--(?=[\s\x00-\x1f]|\z)[^\n]*+|\#[^\n]*+', '`(?:[^`]++|``)*+`'],
            'pgsql' => ['--[^\n]*+', '"(?:[^"]++|"")*+"'],
            'sqlite' => ['--[^\n]*+', self::SQLITE_NAME . '|`(?:[^`]++|``)*+`|\[[^\]]*+\]'],
            'sqlsrv' => ['--[^\n]*+', '\[(?:[^\]]++|\]\])*+\]'],
        ];
        $driver = $driver === 'mariadb' ? 'mysql' : $driver;
        // The settings of the server decide if "\" escapes a quote.
        if (! isset($rules[$driver]) || strlen($sql) > self::MAX_SQL || preg_match('~\\\\[\'"]~', $sql) === 1) {
            return null;
        }
        [$comment, $name] = $rules[$driver];
        $text = '(?:(?<!\w)(?:[ebnx]|u&))?\'(?:[^\']++|\'\')*+\'';
        $text .= match ($driver) {
            'mysql', 'sqlsrv', 'sqlite' => '|"(?:[^"]++|"")*+"',
            'pgsql' => '|(?<![\w$\x80-\xff])(?<tag>\$(?:' . self::TAG . ')?\$).*?(?-i:\k<tag>)',
        };
        $number = '(?<![\w$\x80-\xff])(?:0x[\da-f]++|(?:\d[\d_]*+(?:\.\d*+)?|\.\d++)(?:e[+\-]?\d++)?)';
        // The start of a text, a name or a comment that has no end. In
        // PostgreSQL, "$a$" after a letter or a digit is not certain.
        $open = '[\'"`]|/\*' . ($driver === 'pgsql' ? '|\$(?:' . self::TAG . ')?\$' : '') . (in_array($driver, ['sqlite', 'sqlsrv'], true) ? '|\[' : '');
        $certain = true;
        $result = preg_replace_callback(
            "~(?<comment>/\\*.*?\\*/|{$comment})|(?<name>{$name})|(?<value>{$text}|{$number})|(?<open>(?:{$open}).*+)~si",
            static function (array $match) use (&$certain): string {
                if ($match['comment'] !== null) {
                    // PostgreSQL has comments in comments, MySQL runs "/*!", and
                    // the databases do not agree on a line that ends with "\r".
                    $isBlock = str_starts_with($match['comment'], '/*');
                    $certain = $certain && ! ($isBlock
                        ? str_starts_with($match['comment'], '/*!') || strpos($match['comment'], '/*', 1) !== false
                        : str_contains(substr($match['comment'], 0, -1), "\r"));

                    return ' ';
                }
                // A comment in "distinct from" can have a value.
                if ($match['open'] !== null || preg_match('~^distinct\s*+[/\-]~i', $match['name'] ?? '') === 1) {
                    $certain = false;
                }

                return $match['value'] !== null ? '?' : $match[0];
            },
            $sql,
            flags: PREG_UNMATCHED_AS_NULL,
        );
        $result = $certain && $result !== null ? preg_replace('~\?(?:\s*+,\s*+\?)+~', '?, ...', $result) : null;

        return $result === null ? null : substr(trim($result), 0, 8192);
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
