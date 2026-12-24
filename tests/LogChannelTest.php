<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Support\Facades\Log;
use RuntimeException;

final class LogChannelTest extends TestCase
{
    public function test_a_log_call_with_a_placeholder_keeps_the_template(): void
    {
        Log::error('Order {order} failed', ['order' => 42, 'tenant' => 'acme']);
        $event = $this->onlyEvent();

        self::assertSame('error', $event['level']);
        self::assertSame('Order 42 failed', $event['message']['formatted']);
        self::assertSame('Order {order} failed', $event['message']['template']);
        self::assertSame('mothtrap', $event['logger']);
        self::assertSame(['order' => 42, 'tenant' => 'acme'], $event['extra']);
    }

    public function test_a_record_below_the_level_is_only_a_breadcrumb(): void
    {
        Log::info('Cart loaded', ['items' => 2]);
        Log::warning('Stock is low');
        $event = $this->onlyEvent();

        self::assertSame('warning', $event['level']);
        self::assertSame('Cart loaded', $event['breadcrumbs'][0]['message']);
        self::assertSame('log', $event['breadcrumbs'][0]['category']);
        self::assertSame(['items' => 2], $event['breadcrumbs'][0]['data']);
    }

    public function test_the_levels_map_to_the_protocol(): void
    {
        $this->app['config']->set('logging.channels.everything', ['driver' => 'mothtrap', 'level' => 'debug', 'name' => 'everything']);
        $log = Log::channel('everything');
        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as $level) {
            $log->log($level, 'A ' . $level . ' record');
        }
        $levels = array_map(static fn(array $event): string => $event['level'], $this->sentEvents());

        self::assertSame(['debug', 'info', 'info', 'warning', 'error', 'critical', 'fatal', 'fatal'], $levels);
    }

    public function test_an_exception_in_the_context_is_sent_as_an_exception(): void
    {
        Log::warning('Import failed', ['exception' => new RuntimeException('bad row'), 'row' => 7]);
        $event = $this->onlyEvent();

        self::assertSame('warning', $event['level']);
        self::assertSame('bad row', $event['exceptions'][0]['message']);
        self::assertSame(['type' => 'laravel.log', 'handled' => true], $event['exceptions'][0]['mechanism']);
        self::assertSame(['log_message' => 'Import failed', 'row' => 7], $event['extra']);
    }

    public function test_a_text_under_the_key_exception_stays(): void
    {
        Log::warning('Import failed', ['exception' => 'bad row 7']);
        Log::warning('Next');
        [$event, $next] = $this->sentEvents();

        self::assertSame('Import failed', $event['message']['formatted']);
        self::assertSame(['exception' => 'bad row 7'], $event['extra']);
        self::assertSame(['exception' => 'bad row 7'], $next['breadcrumbs'][0]['data']);
    }

    public function test_an_exception_that_the_handler_reported_and_laravel_logged_makes_one_event(): void
    {
        // report() sends through the reportable hook, then Laravel logs the
        // same exception to the stack, which has the mothtrap channel.
        report(new RuntimeException('log_no_double'));
        $event = $this->onlyEvent();

        self::assertSame('laravel.exception_handler', $event['exceptions'][0]['mechanism']['type']);
    }
}
