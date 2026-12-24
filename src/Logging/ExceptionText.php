<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Logging;

use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Env;
use Mothtrap\Laravel\Integrations\SqlText;

/**
 * Reads the text that PHP makes of an exception. Log::error($exception) gives
 * this text to the channel, and not the exception. It has the message, the
 * paths of the server and the stack.
 *
 * A person can write such a text, for example in a form that the app logs. So
 * a path in it is only a text, until PHP says that it already runs this file.
 * The class reads no file.
 *
 * The class keeps no argument of a call. An argument can be a password.
 *
 * @internal
 */
final class ExceptionText
{
    private const STACK = "\nStack trace:\n";

    /** The start of a line of the stack, up to the arguments. */
    private const CALL = '~^#(\d{1,9}) (?:\[internal function\]|(.+?)\((\d{1,9})\)): ((?:[^\s({]|\{[^}]{0,1024}\})+)\(~';

    /**
     * A call of a stack in any text, with its arguments. The core can cut the
     * text in an argument. The pattern reads only the first "(12): " after a
     * "#1", so its time does not grow with the square of the text.
     */
    private const ARGUMENTS = '~#\d{1,9} (?>\[internal function\]: |[^\n]{1,4096}?\(\d{1,9}\): )(?:[^\s({]|\{[^}\n]{0,1024}\})++\K\([^\n]++~';

    private const LAST = '~^#(\d{1,9}) \{main\}(.*)$~';

    /** The builder of the core keeps 250 frames. A longer stack than this is not exact. */
    private const MAX_LINES = 10000;

    /**
     * @param  string  $message  The text with no stack and, if possible, with no path.
     * @param  array{file: string, line: int, trace: list<array<string, mixed>>}|null  $origin  The place and the stack of the exception. It is null if the text is not exact, or if PHP does not run one of the files.
     * @param  array<string, list<string>>  $extra
     */
    private function __construct(
        public readonly string $message,
        public readonly ?array $origin = null,
        public readonly array $extra = [],
    ) {}

    /**
     * Returns null for a text with no stack of PHP.
     */
    public static function read(string $text): ?self
    {
        $end = strrpos($text, self::STACK);
        if ($end === false || ! str_contains($text, self::STACK . '#0 ')) {
            return null;
        }
        // A value in the SQL of a QueryException can look like a stack or like
        // the next exception. The end of the SQL is never certain, so the
        // title comes from the text before it: it is the database error.
        $safe = SqlText::cutMessage($text);
        $hasSql = $safe !== $text;
        $parts = self::parts($safe);
        // If the text does not end with a stack, the last stack can be a value
        // in the SQL, for example in the message of a QueryException.
        $isWhole = preg_match('~\n#\d{1,9} \{main\}$~D', substr($text, -20)) === 1;
        // PHP writes the first cause first, and the exception itself last.
        $last = (string) array_pop($parts);
        $extra = [];
        foreach (array_slice(array_reverse($parts), 0, 9) as $part) {
            $extra['previous'][] = self::clean(self::head($part));
        }
        [$message] = self::place(self::head($last));
        $message = self::clean($message);
        if ($hasSql && ! $isWhole) {
            return new self($message, null, $extra);
        }

        // The last stack is always after the SQL. With no SQL, two stacks in
        // one part are not one exception.
        $isOne = $hasSql || substr_count($last, self::STACK) === 1;
        $stack = $isOne ? substr($text, $end + strlen(self::STACK)) : substr($last, strlen(self::head($last)) + 1);
        $lines = explode("\n", $stack, self::MAX_LINES);
        $rest = '';
        $trace = $isOne ? self::trace($lines, $rest) : null;
        [, $file, $line] = self::place(substr($text, 0, $end));
        if ($trace !== null && $file !== null && self::isRunning($file, $trace)) {
            return new self($message . $rest, ['file' => $file, 'line' => $line, 'trace' => $trace], $extra);
        }
        foreach ($lines as $line) {
            if (preg_match(self::CALL, substr($line, 0, 2048), $match) === 1) {
                $extra['stack'][] = $match[0] . ')';
            } elseif (preg_match(self::LAST, $line, $match) === 1) {
                $extra['stack'][] = "#{$match[1]} {main}";
            }
        }

        // The stack of another language stays in the message.
        return $extra === [] && ! $hasSql ? null : new self($message . $rest, null, $extra);
    }

    /**
     * Says fast if a text can have a call of a stack.
     */
    public static function hasCalls(string $text): bool
    {
        return str_contains($text, '): ') && preg_match('~#\d++ ~', $text) === 1 || str_contains($text, ' [internal function]: ');
    }

    /**
     * Removes the arguments of the calls from a text, for example from the
     * result of getTraceAsString(). PHP writes them when
     * zend.exception_ignore_args is off, and one of them can be a password.
     */
    public static function withoutArguments(string $text): string
    {
        // If PCRE stops at a limit, the text can still have an argument.
        return self::hasCalls($text) ? preg_replace(self::ARGUMENTS, '()', $text) ?? '[a stack that the SDK cannot read]' : $text;
    }

    /**
     * @return list<string>
     */
    private static function parts(string $text): array
    {
        return preg_split('~(?<=\{main\})\n\nNext ~', $text) ?: [$text];
    }

    private static function head(string $part): string
    {
        $head = strstr($part, self::STACK, true);

        return $head === false ? $part : $head;
    }

    /**
     * Cuts " in file:line" from the end of a text.
     *
     * @return array{string, string|null, int}
     */
    private static function place(string $head): array
    {
        $end = substr($head, -4200);
        if (preg_match('~^(.*) in ((?:/|[a-z]:[/\\\\]|\\\\\\\\|[a-z][\w.+\-]*://)[^\n]*):(\d{1,20})$~Dsi', $end, $match) !== 1) {
            return [$head, null, 0];
        }

        return [substr($head, 0, -strlen($end)) . $match[1], strlen($match[3]) < 10 ? $match[2] : null, (int) $match[3]];
    }

    /**
     * Says if PHP already runs all these files in this process. The config
     * files and the cached config can have the secrets of the app, so none of
     * them is valid.
     *
     * @param  list<array<string, mixed>>  $trace
     */
    private static function isRunning(string $file, array $trace): bool
    {
        $files = array_filter([$file, ...array_column($trace, 'file')], is_string(...));
        if (array_diff($files, get_included_files()) !== [] || preg_grep('~[/\\\\]bootstrap[/\\\\]cache[/\\\\]~', $files) !== []) {
            return false;
        }
        $app = Container::getInstance();
        $folder = $app instanceof Application ? $app->configPath() : '';
        // PHP gives the real path of a file, and the path of the app can have a link.
        foreach (array_filter([$folder, $folder === '' ? '' : (string) realpath($folder)]) as $path) {
            if (array_filter($files, static fn(string $file): bool => str_starts_with($file, rtrim($path, '/\\') . DIRECTORY_SEPARATOR)) !== []) {
                return false;
            }
        }
        $config = Env::get('APP_CONFIG_CACHE');

        return ! is_string($config) || $config === '' || array_filter($files, static fn(string $file): bool => str_ends_with($file, ltrim($config, './'))) === [];
    }

    /**
     * PHP puts the path of the file in the name of an anonymous class.
     */
    private static function clean(string $head): string
    {
        return preg_replace('~@anonymous\x00[^\x00\n]*?:\d+\$[0-9a-f]+~', '@anonymous', $head) ?? $head;
    }

    /**
     * Returns the entries of the stack, or null if a line is missing or has
     * another form.
     *
     * @param  list<string>  $lines
     * @param  string  $rest  Gets the text of the app after the stack.
     *
     * @return list<array<string, mixed>>|null
     */
    private static function trace(array $lines, string &$rest): ?array
    {
        $trace = [];
        foreach ($lines as $index => $line) {
            if (preg_match(self::LAST, $line, $match) === 1) {
                $rest = implode("\n", [$match[2], ...array_slice($lines, $index + 1)]);

                return (int) $match[1] === count($trace) ? $trace : null;
            }
            // PHP writes a line break in an argument as "\n".
            if (preg_match(self::CALL, substr($line, 0, 2048), $match) !== 1 || (int) $match[1] !== count($trace)) {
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
