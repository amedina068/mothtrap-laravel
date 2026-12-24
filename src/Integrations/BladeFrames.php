<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Mothtrap\Event\SourceReader;
use Mothtrap\Options;
use Mothtrap\Quiet;
use Mothtrap\Scrubber;
use Mothtrap\Serializer;

/**
 * Changes the frame of a compiled Blade view into a frame of the Blade file.
 * The name of a compiled view is a hash of its path, so it says nothing to a
 * person, and it changes with the release folder.
 *
 * Laravel writes the path of the Blade file at the end of the compiled view,
 * but it writes no lines. The class finds the line by its words, because the
 * compiler can run directives of the app. If no line or two lines are
 * possible, the frame has no line, and its source is the compiled line. No line
 * is better than a wrong line.
 */
final class BladeFrames
{
    private const MAX_FILE_BYTES = 1024 * 1024;

    private const UNKNOWN = '{{-- Mothtrap does not know the line of this file. The next line is from the compiled view. --}}';

    /** A variable, a word or a number. */
    private const WORDS = '~\$?[A-Za-z_\x80-\xff][\w\x80-\xff]*|\d+~';

    /** The code that the compiler puts around an expression. */
    private const WRAPPER = '~<\?php|\?>|\becho e\((?!\\\\)|\becho |\$__env->\w+|\$loop = |\$__empty_\d+ = (?:true|false);|\$__\w+~';

    /** The words that the compiler adds for each directive. A directive of the app is not in this list. */
    private const ADDED = [
        'auth' => 'if auth guard check',
        'can' => 'if app Illuminate Contracts Auth Access Gate class check',
        'canany' => 'if app Illuminate Contracts Auth Access Gate class any',
        'cannot' => 'if app Illuminate Contracts Auth Access Gate class denies',
        'checked' => 'if echo endif',
        'class' => 'Illuminate Support Arr toCssClasses echo e false',
        'disabled' => 'if echo endif',
        'empty' => 'if',
        'extends' => 'array_diff_key get_defined_vars __data __path 1 render',
        'forelse' => 'foreach',
        'guest' => 'if auth guard',
        'include' => 'array_diff_key get_defined_vars __data __path 1 render',
        'includeIf' => 'if exists array_diff_key get_defined_vars __data __path 1 render',
        'includeUnless' => 'array_diff_key get_defined_vars __data __path 1',
        'includeWhen' => 'array_diff_key get_defined_vars __data __path 1',
        'inject' => 'app',
        'isset' => 'if',
        'js' => 'Illuminate Support Js from toHtml',
        'json' => 'json_encode 15 512',
        'lang' => 'app translator get',
        'readonly' => 'if echo endif',
        'required' => 'if echo endif',
        'selected' => 'if echo endif',
        'style' => 'Illuminate Support Arr toCssStyles echo e false',
        'unless' => 'if',
        'vite' => 'app Illuminate Foundation Vite',
    ];

    /** The call that gets the attributes of a component tag, for example <x-card :total="$total" />. */
    private const COMPONENT = '~\$component(?: = [\w\\\\]+::resolve|->withAttributes)\((?:\[\'view\' => \'[^\']*\',\'data\' => )?(.*?)(?: \+ \(isset\(\$attributes\) .*)?\); \?>~';

    /** A component tag that starts and ends on one line. */
    private const TAG = '~<x[\-:][\w.:\-]+((?:"[^"]*+"|\'[^\']*+\'|[^"\'>])*+)>~';

    /** @var array<string, array{path: string, line: int|null, compiled: string}|null> The place of each frame of the last events. */
    private array $places = [];

    public function __construct(
        private readonly Options $options,
        private readonly SourceReader $source = new SourceReader(),
        private readonly ?Scrubber $scrubber = null,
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
            $this->places = array_slice($this->places, -100, null, true) + [$key => $this->place($compiled, $number)];
        }
        $place = $this->places[$key];
        if ($place === null) {
            return $frame;
        }
        ['path' => $path, 'line' => $line, 'compiled' => $code] = $place;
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
        } elseif ($code !== '' && $this->options->contextLines > 0) {
            $frame['context'] = ['pre' => [self::UNKNOWN], 'line' => $code];
        }

        return $frame;
    }

    /**
     * @return array{path: string, line: int|null, compiled: string}|null
     */
    private function place(string $compiled, int $line): ?array
    {
        $code = self::read($compiled);
        // Only the last line comes from the compiler. The view can have the same text.
        if ($code === null || preg_match('~<\?php /\*\*PATH ([^*]+) ENDPATH\*\*/ \?>\s*$~D', substr($code, -5000), $match) !== 1) {
            return null;
        }

        return [
            'path' => $match[1],
            'line' => self::line($code, $line, (string) self::read($match[1])),
            'compiled' => Serializer::cut(trim(explode("\n", $code)[$line - 1] ?? ''), 1024, $this->scrubber),
        ];
    }

    private static function read(string $path): ?string
    {
        $content = Quiet::run(static fn(): string|false => is_file($path) && filesize($path) <= self::MAX_FILE_BYTES ? file_get_contents($path) : false);

        return is_string($content) ? $content : null;
    }

    /**
     * Finds the line of the Blade file that made a line of the compiled view.
     * Both lines must have the same words, apart from the words that the
     * compiler adds. If no line or two lines agree, it returns null.
     */
    public static function line(string $compiled, int $line, string $blade): ?int
    {
        $compiledLines = explode("\n", $compiled);
        $text = $compiledLines[$line - 1] ?? '';
        $isComponent = preg_match(self::COMPONENT, $text) === 1;
        $words = self::compiledWords($text);
        // A directive of the app can compile to the same words as another line.
        if ($words === [] || count(array_filter($compiledLines, static fn(string $other): bool => self::kind($other) === self::kind($text) && self::compiledWords($other) === $words)) > 1) {
            return null;
        }
        // A comment of Blade is not in the compiled view.
        $blade = preg_replace_callback('~\{\{--.*?--\}\}~s', static fn(array $match): string => str_repeat("\n", substr_count($match[0], "\n")), $blade) ?? $blade;
        $lines = [];
        foreach (explode("\n", $blade) as $index => $source) {
            if ($isComponent ? self::hasTag($source, $words) : self::isSource($source, $words)) {
                $lines[] = $index + 1;
            }
        }

        return count($lines) === 1 ? $lines[0] : null;
    }

    private static function kind(string $compiled): string
    {
        return preg_match('~\$component(?: = [\w\\\\]+::resolve|->withAttributes)\(~', $compiled, $match) === 1 ? substr($match[0], 0, 12) : '';
    }

    /**
     * @return list<string>
     */
    private static function compiledWords(string $text): array
    {
        if (preg_match(self::COMPONENT, $text, $match) === 1) {
            return self::words(preg_replace('~\\\\Illuminate\\\\View\\\\Compilers\\\\BladeCompiler::sanitizeComponentAttribute|(?<=\'\.)e\(~', '', $match[1]) ?? '');
        }

        return self::words(preg_replace(self::WRAPPER, ' ', $text) ?? '');
    }

    /**
     * @param  list<string>  $words
     */
    private static function hasTag(string $source, array $words): bool
    {
        preg_match_all(self::TAG, $source, $tags);

        return array_filter($tags[1], static fn(string $attributes): bool => self::words($attributes) === $words) !== [];
    }

    /**
     * @param  list<string>  $words
     */
    private static function isSource(string $source, array $words): bool
    {
        preg_match_all('~(?<![\w@])@(\w+)~', $source, $match);
        $directives = $match[1];
        $added = [];
        foreach ($directives as $directive) {
            array_push($added, ...explode(' ', self::ADDED[$directive] ?? ''));
            if (str_starts_with($directive, 'end')) {
                $added[] = 'endif';
            }
        }
        $found = self::words(preg_replace(self::WRAPPER, ' ', $source) ?? '');

        return array_diff($words, $found, $added) === [] && array_diff($found, $words, $directives) === [];
    }

    /**
     * @return list<string>
     */
    private static function words(string $text): array
    {
        preg_match_all(self::WORDS, $text, $matches);
        $words = array_unique($matches[0]);
        sort($words, SORT_STRING);

        return $words;
    }
}
