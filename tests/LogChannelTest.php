<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Mothtrap\Laravel\Tests\Fixtures\Member;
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

    /**
     * The app logs the full model, so it did not choose the attributes.
     */
    public function test_a_model_in_a_log_context_gives_its_class_and_its_key(): void
    {
        $user = (new Member())->newFromBuilder(['id' => 42, 'name' => 'Ana Ruiz', 'username' => 'ana1', 'email' => 'ana@example.com', 'phone' => '55 1234']);
        $context = ['user' => $user, 'order' => ['buyer' => $user], 'team' => new Collection([$user]), 'n' => 7];
        Log::info('Before', $context);
        Log::error('Login of {user} failed', $context);
        Context::add('user', $user);
        report(new class ($user) extends RuntimeException {
            public function __construct(private readonly Member $user)
            {
                parent::__construct('x');
            }

            /**
             * @return array<string, mixed>
             */
            public function context(): array
            {
                return ['user' => $this->user];
            }
        });
        [$message, $exception] = $this->sentEvents();

        $key = ['__class' => Member::class, 'id' => 42];
        $data = ['user' => $key, 'order' => ['buyer' => $key], 'team' => [$key], 'n' => 7];
        self::assertSame($data, $message['extra']);
        self::assertSame($data, $message['breadcrumbs'][0]['data']);
        self::assertSame('Login of [' . Member::class . '] failed', $message['message']['formatted']);
        self::assertSame([$key], $message['message']['params']);
        self::assertSame(['user' => $key], $exception['contexts']['laravel']);
        self::assertSame(['user' => $key], $exception['extra']['exception_context']);
        $sent = (string) json_encode([$message['extra'], $message['breadcrumbs'], $message['message'], $exception['extra'], $exception['contexts'], $exception['breadcrumbs']]);
        foreach (['Ana Ruiz', 'ana1', 'ana@example.com', '55 1234'] as $value) {
            self::assertStringNotContainsString($value, $sent);
        }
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
        self::assertSame(['row' => 7, 'log_message' => 'Import failed'], $event['extra']);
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
