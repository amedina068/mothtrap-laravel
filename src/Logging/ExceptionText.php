<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Logging;

/**
 * Reads the text that PHP makes of an exception. Log::error($exception) gives
 * this text to the channel, and not the exception. It has the message, the
 * paths of the server and the stack.
 *
 * The class keeps no argument of a call. An argument can be a password.
 *
 * @internal
 */
final class ExceptionText
{
    private const STACK = "\nStack trace:\n";

    /** The start of a line of the stack, up to the arguments. */
    private const CALL = '~^#(\d+) (?:\[internal function\]|(.+?)\((\d+)\)): ((?:[^({]|\{[^}]*\})+)\(~';

    private const LAST = '~^#(\d+) \{main\}(.*)$~';

    /**
     * @param  string  $message  The text with no stack and, if possible, with no path.
     * @param  array{file: string, line: int, trace: list<array<string, mixed>>}|null  $origin  The place and the stack of the exception. It is null if the text is not exact.
     * @param  array<string, list<string>>  $extra
     */
    private function __construct(
        public readonly string $message,
        public readonly ?array $origin = null,
        public readonly array $extra = [],
    ) {}

    /**
     * Returns null for a text with no stack.
     */
    public static function read(string $text): ?self
    {
        if (! str_contains($text, self::STACK . '#0 ')) {
            return null;
        }
        // PHP writes the first cause first, and the exception itself last.
        $parts = array_reverse(explode("\n\nNext ", $text));
        [$head, $stack] = self::split($parts[0]);
        $place = preg_match('~^(.*) in ((?:/|[a-z]:[/\\\\]|\\\\\\\\|[a-z]+://)[^\n]*):(\d+)$~Dsi', $head, $match) === 1 ? $match : null;
        $trace = self::trace($stack, $rest);
        $extra = [];
        foreach (array_slice($parts, 1, 9) as $part) {
            $extra['previous'][] = self::clean(self::split($part)[0]);
        }
        if ($place !== null && $trace !== null) {
            return new self(self::clean($place[1]) . $rest, ['file' => $place[2], 'line' => (int) $place[3], 'trace' => $trace], $extra);
        }
        foreach (explode("\n", $stack) as $line) {
            if (preg_match(self::CALL, $line, $match) === 1) {
                $extra['stack'][] = $match[0] . ')';
            } elseif (preg_match(self::LAST, $line) === 1) {
                $extra['stack'][] = $line;
            }
        }

        return new self(self::clean($place[1] ?? $head), null, $extra);
    }

    /**
     * @return array{string, string}
     */
    private static function split(string $part): array
    {
        $at = strrpos($part, self::STACK);

        return $at === false ? [$part, ''] : [substr($part, 0, $at), substr($part, $at + strlen(self::STACK))];
    }

    /**
     * PHP puts the path of the file in the name of an anonymous class.
     */
    private static function clean(string $head): string
    {
        return preg_replace('~@anonymous\x00.*?:\d+\$[0-9a-f]+~', '@anonymous', $head) ?? $head;
    }

    /**
     * Returns the entries of the stack, or null if a line is missing or has
     * another form.
     *
     * @param-out string $rest The text of the app after the stack.
     *
     * @return list<array<string, mixed>>|null
     */
    private static function trace(string $stack, ?string &$rest): ?array
    {
        $rest = '';
        $trace = [];
        $lines = explode("\n", $stack);
        foreach ($lines as $index => $line) {
            if (preg_match(self::LAST, $line, $match) === 1) {
                $rest = implode("\n", [$match[2], ...array_slice($lines, $index + 1)]);

                return (int) $match[1] === count($trace) ? $trace : null;
            }
            if (preg_match(self::CALL, $line, $match) !== 1 || (int) $match[1] !== count($trace)) {
                // An argument can have a line break.
                if ($line === '' || $line[0] !== '#') {
                    continue;
                }

                return null;
            }
            $entry = ['function' => $match[4]];
            if (preg_match('~^([^:{>]+?)(->|::)(.+)$~', $match[4], $call) === 1) {
                $entry = ['class' => $call[1], 'type' => $call[2], 'function' => $call[3]];
            }
            $trace[] = $match[2] === '' ? $entry : $entry + ['file' => $match[2], 'line' => (int) $match[3]];
        }

        return null;
    }
}
