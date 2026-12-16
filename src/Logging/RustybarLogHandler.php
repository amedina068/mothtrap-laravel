<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Logging;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level as MonologLevel;
use Monolog\LogRecord;
use Rustybar\Client;
use Rustybar\Level;
use Throwable;

/**
 * The handler of the "rustybar" log channel. Each record at or above the
 * level of the channel becomes an event. A record below the level becomes a
 * breadcrumb. A record with an exception that the exception handler already
 * sent is skipped, so one error makes one event.
 */
final class RustybarLogHandler extends AbstractProcessingHandler
{
    public function __construct(
        private readonly Client $client,
        int|string|MonologLevel $level = MonologLevel::Warning,
        bool $bubble = true,
        private readonly string $channel = 'rustybar',
    ) {
        parent::__construct($level, $bubble);
    }

    /**
     * The handler says yes to each record. Laravel 12 and later fire the
     * MessageLogged event only for a record that a handler takes, and the
     * log breadcrumbs come from that event. A record below the level of the
     * channel makes no event.
     */
    public function isHandling(LogRecord $record): bool
    {
        return true;
    }

    public function handle(LogRecord $record): bool
    {
        if (! $this->getLevel()->includes($record->level)) {
            return false;
        }

        return parent::handle($record);
    }

    protected function write(LogRecord $record): void
    {
        $level = Level::fromLogLevel($record->level->getName());
        $context = $record->context;
        $exception = $context['exception'] ?? null;
        unset($context['exception']);

        $fields = ['logger' => $this->channel];
        $extra = array_merge($record->extra, $context);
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
