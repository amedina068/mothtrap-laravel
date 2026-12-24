<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Logging;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level as MonologLevel;
use Monolog\LogRecord;
use Mothtrap\Client;
use Mothtrap\Level;
use Throwable;

/**
 * The handler of the "mothtrap" log channel. Each record at or above the
 * level of the channel becomes an event. A record below the level becomes a
 * breadcrumb. A record with an exception that the exception handler already
 * sent is skipped, so one error makes one event.
 */
final class MothtrapLogHandler extends AbstractProcessingHandler
{
    public function __construct(
        private readonly Client $client,
        int|string|MonologLevel $level = MonologLevel::Warning,
        bool $bubble = true,
        private readonly string $channel = 'mothtrap',
    ) {
        parent::__construct($level, $bubble);
    }

    /**
     * The handler says yes to each record. Laravel 12 and later fire the
     * MessageLogged event only for a record that a handler takes, and the
     * log breadcrumbs come from that event. A record below the level of the
     * channel makes no event. When the SDK is off, only the level counts.
     */
    public function isHandling(LogRecord $record): bool
    {
        return $this->client->isEnabled() || parent::isHandling($record);
    }

    /**
     * The parent class formats the record, but nothing reads that text. The
     * format reads the full context with no limit and runs code of the app, so
     * a query or an exception can occur there. A processor of the app runs as
     * in each other handler.
     */
    public function handle(LogRecord $record): bool
    {
        if (! $this->client->isEnabled() || ! $this->getLevel()->includes($record->level)) {
            return false;
        }
        if ($this->processors !== []) {
            $record = $this->processRecord($record);
        }
        try {
            $this->write($record);
        } catch (Throwable $error) {
            $this->client->logger()->error('The log channel failed: ' . $error->getMessage());
        }

        return ! $this->getBubble();
    }

    protected function write(LogRecord $record): void
    {
        $level = Level::fromLogLevel($record->level->getName());
        $context = $record->context;
        $exception = $context['exception'] ?? null;
        // Some apps log a text under this key. Only an exception object
        // becomes the exception of the event.
        if ($exception instanceof Throwable) {
            unset($context['exception']);
        }

        $fields = ['logger' => $this->channel];
        // With no extra data, the array of the app is not copied.
        $extra = $record->extra === [] ? $context : array_merge($record->extra, $context);
        if ($extra !== []) {
            $fields['extra'] = $extra;
        }

        if ($exception instanceof Throwable) {
            if ($this->client->wasCaptured($exception)) {
                return;
            }
            $this->client->captureException($exception, ['type' => 'laravel.log', 'handled' => true], $level, $fields);

            return;
        }

        $this->client->captureMessage($record->message, $level, $context, $fields);
    }
}
