<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Logging;

use Closure;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level as MonologLevel;
use Monolog\LogRecord;
use Mothtrap\Client;
use Mothtrap\Laravel\EarlyCalls;
use Mothtrap\Laravel\Integrations\ConsoleIntegration;
use Mothtrap\Level;
use Mothtrap\ModelKeys;
use Throwable;

/**
 * The handler of the "mothtrap" log channel. Each record at or above the
 * level of the channel becomes an event. A record below the level becomes a
 * breadcrumb. A record with an exception that the exception handler already
 * sent is skipped, so one error makes one event.
 */
final class MothtrapLogHandler extends AbstractProcessingHandler
{
    /**
     * @param  Client|(Closure(): Client)  $client
     * @param  EarlyCalls|null  $early  Keeps the records until the SDK is ready.
     * @param  list<string>  $keys  The keys of the channel in config/logging.php, for ignore_loggers.
     */
    public function __construct(
        private Client|Closure $client,
        int|string|MonologLevel $level = MonologLevel::Warning,
        bool $bubble = true,
        private readonly string $channel = 'mothtrap',
        private readonly ?EarlyCalls $early = null,
        private readonly array $keys = [],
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
        return ($this->isReady() && $this->client()->isEnabled()) || parent::isHandling($record);
    }

    private function isReady(): bool
    {
        return $this->early === null || $this->early->isReady();
    }

    private function client(): Client
    {
        return $this->client instanceof Client ? $this->client : $this->client = ($this->client)();
    }

    /**
     * The parent class formats the record, but nothing reads that text. The
     * format reads the full context with no limit and runs code of the app, so
     * a query or an exception can occur there. A processor of the app runs as
     * in each other handler.
     */
    public function handle(LogRecord $record): bool
    {
        if (! $this->getLevel()->includes($record->level)) {
            return false;
        }
        if ($this->isReady() && ! $this->client()->isEnabled()) {
            // The exception handler already explained its exceptions.
            if (! $this->isReported($record->context['exception'] ?? null)) {
                $this->client()->explainOff();
            }

            return false;
        }
        if ($this->processors !== []) {
            $record = $this->processRecord($record);
        }
        if ($this->early === null) {
            $this->send($record);
        } else {
            $this->early->run(fn() => $this->send($record));
        }

        return ! $this->getBubble();
    }

    private function isReported(mixed $exception): bool
    {
        return $exception instanceof Throwable && (ConsoleIntegration::isTypingError($exception) || $this->client()->wasCaptured($exception));
    }

    private function send(LogRecord $record): void
    {
        try {
            $this->write($record);
        } catch (Throwable $error) {
            $this->client()->logger()->error('The log channel failed: ' . $error->getMessage());
        }
    }

    protected function write(LogRecord $record): void
    {
        // Laravel also logs each exception that it reports.
        if ($this->isReported($record->context['exception'] ?? null)) {
            return;
        }
        // The event has the name of the channel of the package. A stack of
        // channels gives its own name to the record.
        foreach (array_unique([$record->channel, ...$this->keys]) as $name) {
            if ($name !== $this->channel && $this->client()->ignoresLogger($name)) {
                return;
            }
        }
        $level = Level::fromLogLevel($record->level->getName());
        $context = $record->context;
        $exception = $context['exception'] ?? null;
        // Some apps log a text under this key. Only an exception object
        // becomes the exception of the event.
        if ($exception instanceof Throwable) {
            unset($context['exception']);
        }

        $fields = ['logger' => $this->channel];
        // A model in a log line gives its class and its key. With no extra data
        // and no object, the array of the app is not copied.
        $context = ModelKeys::in($context);
        $extra = $record->extra === [] ? $context : array_merge(ModelKeys::in($record->extra), $context);
        if ($extra !== []) {
            $fields['extra'] = $extra;
        }

        if ($exception instanceof Throwable) {
            // The message of the event is the message of the exception.
            if ($record->message !== '' && $record->message !== $exception->getMessage() && ! isset($extra['log_message'])) {
                $fields['extra'] = $extra + ['log_message' => ExceptionText::read($record->message)->message ?? $record->message];
            }
            $this->client()->captureException($exception, ['type' => 'laravel.log', 'handled' => true], $level, $fields);

            return;
        }

        // Log::error($exception) gives the exception as a text with its stack.
        // The paths in this text make a new issue after each deploy.
        $text = ExceptionText::read($record->message);
        if ($text !== null) {
            if ($text->origin !== null) {
                ['file' => $file, 'line' => $line, 'trace' => $trace] = $text->origin;
                $fields['stacktrace'] = ['frames' => $this->client()->eventFactory()->stacktrace()->build($file, $line, $trace)];
            }
            if ($text->extra !== []) {
                $fields['extra'] = $extra + $text->extra;
            }
        }
        // The app logged an exception under another key. The event keeps the
        // message of the app, and it gets the frames.
        foreach ($context as $value) {
            if ($value instanceof Throwable) {
                $fields['stacktrace'] = ['frames' => $this->client()->eventFactory()->stacktrace()->fromThrowable($value)];
                break;
            }
        }

        $this->client()->captureMessage($text === null ? $record->message : $text->message, $level, $context, $fields);
    }
}
