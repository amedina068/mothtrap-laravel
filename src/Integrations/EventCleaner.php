<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Illuminate\Database\QueryException;
use Mothtrap\Laravel\Logging\ExceptionText;
use Mothtrap\ModelKeys;
use Mothtrap\Scrubber;
use Mothtrap\Serializer;

/**
 * Removes the SQL of a database error and the arguments of the calls in a
 * stack from all the texts of an event. The scrubber of the core does not know
 * these texts.
 *
 * The app can put any value in the free-form data, for example 200,000 rows
 * or an exception object. So the class first makes a copy with the limits of
 * the core, in which each object is text or an array, and it reads the copy.
 */
final class EventCleaner
{
    /** The limits of the core for the free-form data of an event. */
    private const DATA_DEPTH = 3;

    private const CONTEXT_DEPTH = Serializer::MAX_DEPTH - 1;

    /**
     * The core applies its limit of 100 keys again to the copy. A copy with
     * 98 keys, the class name and the note "[7 more items]" stays the same.
     */
    private const COPY_KEYS = Serializer::MAX_KEYS - 2;

    /**
     * @param  Scrubber|null  $scrubber  Reads a long text before the cut.
     * @param  Scrubber|null  $userScrubber  Does the same for the user. It keeps an email address.
     */
    public function __construct(private readonly ?Scrubber $scrubber = null, private readonly ?Scrubber $userScrubber = null) {}

    /**
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    public function clean(array $event): array
    {
        if (is_array($event['exceptions'] ?? null)) {
            $event['exceptions'] = array_map($this->exception(...), $event['exceptions']);
        }
        if (isset($event['extra'])) {
            $event['extra'] = $this->data($event['extra'], Serializer::MAX_DEPTH);
        }
        if (is_array($event['contexts'] ?? null)) {
            foreach (array_slice($event['contexts'], 0, Serializer::MAX_KEYS, true) as $name => $context) {
                // The core drops a context that is not an array.
                if (is_array($context)) {
                    $event['contexts'][$name] = $this->data($context, self::CONTEXT_DEPTH);
                }
            }
        }
        if (is_array($event['message'] ?? null)) {
            $event['message'] = $this->parts($event['message']);
        }
        // The core moves an unknown field of the user to user.data.
        if (is_array($event['user'] ?? null)) {
            $event['user'] = array_map(fn(mixed $value): mixed => $this->data($value, self::DATA_DEPTH, $this->userScrubber), ModelKeys::in($event['user']));
        }
        if (is_array($event['breadcrumbs'] ?? null)) {
            $event['breadcrumbs'] = array_map(fn(mixed $crumb): mixed => is_array($crumb) ? $this->parts($crumb) : $crumb, $event['breadcrumbs']);
        }
        foreach (['tags', 'fingerprint'] as $key) {
            if (is_array($event[$key] ?? null)) {
                $event[$key] = array_map(fn(mixed $value): mixed => is_string($value) ? self::text($value) : $value, $event[$key]);
            }
        }
        if (is_string($event['transaction'] ?? null)) {
            $event['transaction'] = self::text($event['transaction']);
        }

        return $event;
    }

    /**
     * Removes the SQL, and the arguments in a stack that the app wrote as a
     * text, for example with getTraceAsString().
     */
    private static function text(string $text): string
    {
        return ExceptionText::withoutArguments(SqlText::cutMessage($text));
    }

    private function exception(mixed $exception): mixed
    {
        if (is_array($exception) && is_string($exception['message'] ?? null)) {
            $isQuery = is_string($exception['type'] ?? null) && is_a(explode('@', $exception['type'])[0], QueryException::class, true);
            $exception['message'] = self::text($isQuery ? SqlText::cutQueryException($exception['message']) : $exception['message']);
        }

        return $exception;
    }

    /**
     * Cleans the message or a breadcrumb: some texts, and one field with
     * free-form data.
     *
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private function parts(array $value): array
    {
        foreach (['message', 'formatted', 'template'] as $key) {
            if (is_string($value[$key] ?? null)) {
                $value[$key] = self::text($value[$key]);
            }
        }
        foreach (['data', 'params'] as $key) {
            if (isset($value[$key])) {
                $value[$key] = $this->data($value[$key], self::DATA_DEPTH);
            }
        }

        return $value;
    }

    /**
     * Returns the same value when it has no object and no text to clean. The
     * core then applies its limits.
     */
    private function data(mixed $value, int $depth, ?Scrubber $scrubber = null): mixed
    {
        $nodes = Serializer::MAX_NODES;
        if (self::isClean($value, $depth, $nodes)) {
            return $value;
        }

        return $this->deep((new Serializer($depth, maxKeys: self::COPY_KEYS, scrubber: $scrubber ?? $this->scrubber))->serialize($value));
    }

    private function deep(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::text($value);
        }

        return is_array($value) ? array_map($this->deep(...), $value) : $value;
    }

    /**
     * Reads only the part of a value that the core keeps. An object is not
     * clean, because its text is not known before the copy.
     */
    private static function isClean(mixed $value, int $depth, int &$nodes): bool
    {
        if (is_string($value)) {
            return ! str_contains($value, 'SQL: ') && ! ExceptionText::hasCalls($value);
        }
        if (! is_array($value) || $depth === 0) {
            return ! is_object($value);
        }
        $keys = 0;
        foreach ($value as $item) {
            if (++$keys > Serializer::MAX_KEYS || --$nodes < 0) {
                break;
            }
            if ((is_string($item) || is_array($item) || is_object($item)) && ! self::isClean($item, $depth - 1, $nodes)) {
                return false;
            }
        }

        return true;
    }
}
