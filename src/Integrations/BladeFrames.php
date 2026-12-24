<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Mothtrap\Event\SourceReader;
use Mothtrap\Options;
use Mothtrap\Quiet;

/**
 * Changes the frame of a compiled Blade view into a frame of the Blade file.
 * The name of a compiled view is a hash of its path, so it says nothing to a
 * person, and it changes with the release folder.
 *
 * Laravel writes the path of the Blade file at the end of the compiled view,
 * but it writes no lines. The class finds the line by its words, because the
 * compiler can run directives of the app. If two lines are possible, the frame
 * has no line. No line is better than a wrong line.
 */
final class BladeFrames
{
    private const MAX_FILE_BYTES = 1024 * 1024;

    /** A variable, a word or a number. */
    private const WORDS = '~\$?[A-Za-z_\x80-\xff][\w\x80-\xff]*|\d+~';

    /** The words that the compiler adds. They are not in the Blade file. */
    private const ADDED = [
        'php', 'echo', 'e', 'make', 'render', 'array_diff_key', 'get_defined_vars', 'addLoop', 'incrementLoopIndices', 'getLastLoop', 'popLoop',
        'startSection', 'stopSection', 'yieldContent', 'startPush', 'stopPush', 'renderComponent', 'startComponent', 'resolve', 'withAttributes',
        'withName', 'shouldRender', 'data', 'Illuminate', 'View', 'Support', 'Js', 'from', 'sanitizeComponentAttribute', 'BladeCompiler',
        'Compilers', 'AnonymousComponent', 'component', 'unset', 'isset', 'all', 'getIterator', 'app', 'endif', 'endforeach', 'endfor', 'endwhile',
        '$loop', '$component', '$attributes',
    ];

    /** @var array<string, array{path: string, line: int|null}|null> The place of each frame of the last events. */
    private array $places = [];

    public function __construct(
        private readonly Options $options,
        private readonly SourceReader $source = new SourceReader(),
    ) {}

    /**
     * @param  array<mixed>  $frame
     * @return array<mixed>
     */
    public function change(array $frame): array
    {
        $compiled = $frame['abs_path'] ?? null;
        if (! is_string($compiled) || preg_match('~[/\\\\][0-9a-f]{32,40}\.php$~', $compiled) !== 1) {
            return $frame;
        }
        $number = is_int($frame['line'] ?? null) ? $frame['line'] : 0;
        // A view that includes itself has many frames of one line.
        $key = $compiled . ':' . $number . ':' . (string) Quiet::run(static fn(): int|false => filemtime($compiled));
        if (! array_key_exists($key, $this->places)) {
            $this->places = array_slice($this->places, -100, null, true) + [$key => self::place($compiled, $number)];
        }
        $place = $this->places[$key];
        if ($place === null) {
            return $frame;
        }
        ['path' => $path, 'line' => $line] = $place;
        // The function is the "require" of Laravel, or the handler that wraps
        // the exception of a view.
        unset($frame['function'], $frame['line'], $frame['context']);
        $root = rtrim((string) $this->options->projectRoot, '/\\') . DIRECTORY_SEPARATOR;
        $frame['file'] = str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
        $frame['abs_path'] = $path;
        if ($line !== null) {
            $frame['line'] = $line;
            $context = $this->source->context($path, $line, $this->options->contextLines);
            if ($context !== null) {
                $frame['context'] = $context;
            }
        }

        return $frame;
    }

    /**
     * @return array{path: string, line: int|null}|null
     */
    private static function place(string $compiled, int $line): ?array
    {
        $code = self::read($compiled);
        if ($code === null || preg_match('~/\*\*PATH (.+?) ENDPATH\*\*/~', substr($code, -5000), $match) !== 1) {
            return null;
        }

        return ['path' => $match[1], 'line' => self::line($code, $line, (string) self::read($match[1]))];
    }

    private static function read(string $path): ?string
    {
        $content = Quiet::run(static fn(): string|false => is_file($path) && filesize($path) <= self::MAX_FILE_BYTES ? file_get_contents($path) : false);

        return is_string($content) ? $content : null;
    }

    /**
     * Finds the line of the Blade file that made a line of the compiled view.
     */
    public static function line(string $compiled, int $line, string $blade): ?int
    {
        $compiledLines = explode("\n", $compiled);
        $words = self::words($compiledLines[$line - 1] ?? '');
        if ($words === []) {
            return null;
        }
        $variables = array_filter($words, static fn(string $word): bool => $word[0] === '$');
        $best = [];
        $bestScore = null;
        // A comment of Blade is not in the compiled view.
        $blade = preg_replace_callback('~\{\{--.*?--\}\}~s', static fn(array $match): string => str_repeat("\n", substr_count($match[0], "\n")), $blade) ?? $blade;
        foreach (explode("\n", $blade) as $index => $text) {
            $found = self::words($text);
            $same = count(array_intersect($words, $found));
            if ($same === 0 || array_diff($variables, $found) !== []) {
                continue;
            }
            // The words that only the Blade line has count against it.
            $score = [$same, -count(array_diff($found, $words))];
            if ($bestScore === null || $score > $bestScore) {
                $best = [];
                $bestScore = $score;
            }
            if ($score === $bestScore) {
                $best[] = $index + 1;
            }
        }
        if (count($best) <= 1) {
            return $best[0] ?? null;
        }
        // The same line can be in the file more than one time. The order is
        // the same in both files.
        $equal = array_keys($compiledLines, $compiledLines[$line - 1], true);

        return count($equal) === count($best) ? $best[(int) array_search($line - 1, $equal, true)] : null;
    }

    /**
     * @return list<string>
     */
    private static function words(string $text): array
    {
        preg_match_all(self::WORDS, $text, $matches);

        return array_values(array_filter(
            array_unique($matches[0]),
            static fn(string $word): bool => ! str_starts_with($word, '$__') && ! in_array($word, self::ADDED, true),
        ));
    }
}
