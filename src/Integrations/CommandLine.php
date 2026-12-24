<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Mothtrap\Scrubber;

/**
 * Filters the values of the command options with a sensitive name, for
 * example --password=x and --token x. A failed scheduled task has its command
 * line in the exception message, in the transaction and in contexts.schedule.
 *
 * Each pattern reads the text one time, with no backtracking.
 */
final class CommandLine
{
    /** The quote before the option, and the name of the option. */
    private const OPTION = '~(?<![\w\-])(["\']?)--([A-Za-z0-9][\w.:\-\[\]]*+)~';

    /** The space before a separate value. A text that starts with "-" is the next option. */
    private const SPACE = '~\G["\']?\s++(?!["\']?-)~';

    /**
     * The value in a quoted option, for example '--token=a b'. The closing
     * quote stays. A shell writes a single quote in the value as '\'' or '"'"'.
     */
    private const QUOTED = ['"' => '~\G(?:[^"\\\\]++|\\\\.)*+~s', "'" => '~\G[^\']*+(?:\'(?:\\\\\'|"\'")\'[^\']*+)*+~'];

    /**
     * A value in shell syntax. It can have quoted parts. When it starts with a
     * quote and the text has no closing quote, the value ends with the text.
     */
    private const VALUE = '~\G(?:"(?:[^"\\\\]++|\\\\.)*+(?:"|\z)|\'[^\']*+(?:\'|\z))?+'
        . '(?:[^\s"\'\\\\]++|\\\\.|"(?:[^"\\\\\n]++|\\\\.)*+"|\'[^\'\n]*+\')*+~s';

    public function __construct(private readonly Scrubber $scrubber) {}

    public function filter(string $text): string
    {
        if (! str_contains($text, '--')) {
            return $text;
        }
        $out = '';
        $copied = 0;
        $offset = 0;
        while (($found = preg_match(self::OPTION, $text, $match, PREG_OFFSET_CAPTURE, $offset)) === 1) {
            $offset = $match[0][1] + strlen($match[0][0]);
            if (! $this->scrubber->isSensitive($match[2][0])) {
                continue;
            }
            $quote = $match[1][0];
            if (($text[$offset] ?? '') === '=') {
                $start = $offset + 1;
                $pattern = $quote === '' ? self::VALUE : self::QUOTED[$quote];
            } elseif (preg_match(self::SPACE, $text, $space, 0, $offset) === 1) {
                $start = $offset + strlen($space[0]);
                $pattern = self::VALUE;
            } else {
                continue;
            }
            if (preg_match($pattern, $text, $value, 0, $start) !== 1) {
                return Scrubber::NOT_SCRUBBED;
            }
            $offset = $start + strlen($value[0]);
            if ($value[0] !== '') {
                $out .= substr($text, $copied, $start - $copied) . Scrubber::FILTERED;
                $copied = $offset;
            }
        }

        // PCRE stopped at one of its limits. The text can still have a secret.
        return $found === false ? Scrubber::NOT_SCRUBBED : $out . substr($text, $copied);
    }
}
