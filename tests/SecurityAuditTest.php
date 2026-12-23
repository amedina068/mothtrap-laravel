<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\View\ViewException;
use Mothtrap\Client;
use Mothtrap\Laravel\ClientFactory;
use Mothtrap\Laravel\Integrations\SqlText;
use Mothtrap\Laravel\Tests\Fixtures\LoggingBeforeSend;
use Mothtrap\Laravel\Tests\Fixtures\OrderWithAccessor;
use Mothtrap\Options;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PDOException;
use RuntimeException;

/**
 * The Laravel repro cases of the security audit of 2026-12-16: P1, P8, P9,
 * P10, P11, P14 and P17.
 */
final class SecurityAuditTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('cache.default', 'array');
    }

    protected function loggingBeforeSend($app): void
    {
        $this->override($app, ['mothtrap.before_send' => LoggingBeforeSend::class]);
    }

    protected function disabled($app): void
    {
        $this->override($app, ['mothtrap.enabled' => false]);
    }

    protected function urlWithUserInfo($app): void
    {
        $this->override($app, ['mothtrap.url' => 'https://deploy:url-password@mothtrap.test']);
    }

    public function test_p1_a_query_exception_is_sent_without_the_sql_and_the_bindings(): void
    {
        $previous = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'bob@example.com' for key 'users_email_unique'");
        report(new QueryException('testing', 'insert into users (email, password) values (?, ?)', ['bob@example.com', 'hash-of-hunter2'], $previous));

        $event = $this->onlyEvent();

        self::assertSame(QueryException::class, $event['exceptions'][0]['type']);
        self::assertSame("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '[Filtered]' for key 'users_email_unique'", $event['exceptions'][0]['message']);
        // The source lines of this test hold the values, so look at the messages only.
        $messages = implode("\n", array_map(static fn(array $exception): string => $exception['message'] ?? '', $event['exceptions']));
        foreach (['bob@example.com', 'hash-of-hunter2', 'insert into users'] as $secret) {
            self::assertStringNotContainsString($secret, $messages);
        }
    }

    public function test_p1_the_cut_covers_each_exception_that_copies_the_sql(): void
    {
        $query = new QueryException('mysql', 'update users set token = ? where id = ?', ['secret-value', 7], new PDOException('SQLSTATE[40001]: Deadlock found'));
        // Laravel makes such a PDOException for a deadlock, and a
        // ViewException for an error in a Blade view.
        $copies = [
            new class ($query->getMessage(), 0, $query) extends PDOException {},
            new ViewException($query->getMessage() . ' (View: /app/orders.blade.php)', 0, 1, __FILE__, __LINE__, $query),
            new RuntimeException('The import failed: ' . $query->getMessage(), 0, $query),
        ];
        foreach ($copies as $copy) {
            report($copy);
        }
        Log::error($query->getMessage(), ['reason' => $query->getMessage(), 'exception' => $query->getMessage()]);
        Log::error('last');
        $events = $this->sentEvents();

        $texts = [];
        foreach ($events as $event) {
            foreach ($event['exceptions'] ?? [] as $exception) {
                $texts[] = $exception['message'];
            }
            $texts[] = json_encode([$event['message'] ?? null, $event['extra'] ?? null, $event['breadcrumbs'] ?? null]);
        }
        $text = implode("\n", $texts);
        self::assertCount(5, $events);
        self::assertStringNotContainsString('secret-value', $text);
        self::assertStringNotContainsString('update users', $text);
        self::assertSame('SQLSTATE[40001]: Deadlock found', $events[0]['exceptions'][0]['message']);
        self::assertSame('The import failed: SQLSTATE[40001]: Deadlock found', $events[2]['exceptions'][0]['message']);
        self::assertSame('SQLSTATE[40001]: Deadlock found', $events[3]['extra']['reason']);
    }

    public function test_p1_the_cut_keeps_a_message_with_no_sql(): void
    {
        self::assertSame('SQLSTATE[HY000]: General error', SqlText::cutQueryException('SQLSTATE[HY000]: General error'));
        self::assertSame('SQLSTATE[42S02]: Base table not found', SqlText::cutQueryException('SQLSTATE[42S02]: Base table not found (SQL: select * from x where token = abc)'));
    }

    public function test_p8_a_model_is_sent_with_no_accessor_and_no_hidden_attribute(): void
    {
        OrderWithAccessor::$accessorCalls = 0;
        $order = new OrderWithAccessor(['id' => 7, 'status' => 'paid', 'secret_note' => 'internal']);
        $this->client()->configureScope(static fn($scope) => $scope->setExtra('order', $order));
        $this->client()->captureMessage('order failed');

        $event = $this->onlyEvent();

        self::assertSame(0, OrderWithAccessor::$accessorCalls);
        self::assertSame(['__class' => OrderWithAccessor::class, 'id' => 7, 'status' => 'paid'], $event['extra']['order']);
    }

    public function test_p9_a_log_breadcrumb_keeps_a_copy_and_its_message_is_scrubbed(): void
    {
        $cart = new \stdClass();
        $cart->items = 2;
        Log::info('Cart of ana@example.com loaded', ['cart' => $cart]);
        $cart->items = 99;
        Log::warning('Stock is low');

        $event = $this->onlyEvent();

        self::assertSame('Cart of [Filtered] loaded', $event['breadcrumbs'][0]['message']);
        self::assertSame(['__class' => 'stdClass', 'items' => 2], $event['breadcrumbs'][0]['data']['cart']);
    }

    #[DefineEnvironment('loggingBeforeSend')]
    public function test_p10_before_send_that_logs_to_the_mothtrap_channel_does_not_recurse(): void
    {
        LoggingBeforeSend::$calls = 0;
        Log::error('first');

        $events = $this->sentEvents();

        self::assertSame(1, LoggingBeforeSend::$calls);
        self::assertCount(1, $events);
        self::assertSame('first', $events[0]['message']['formatted']);
    }

    public function test_p11_two_apps_on_one_cache_do_not_share_the_turn_off_state(): void
    {
        $config = ['cache_store' => 'array'] + (array) $this->app['config']->get('mothtrap');
        $first = ClientFactory::options($this->app, ['key' => 'rbs_' . str_repeat('a', 32)] + $config);
        $second = ClientFactory::options($this->app, ['key' => 'rbs_' . str_repeat('b', 32)] + $config);
        $firstClient = new Client(new Options($first));
        $secondClient = new Client(new Options($second));

        $firstClient->state()->disable('invalid_key');

        self::assertSame('invalid_key', $firstClient->state()->disabledReason());
        self::assertNull($secondClient->state()->disabledReason());
        self::assertNull(Cache::store('array')->get('mothtrap.disabled'));
        self::assertNotNull(Cache::store('array')->get('mothtrap.' . sha1('http://mothtrap.test|rbs_' . str_repeat('a', 32)) . '.disabled'));
    }

    #[DefineEnvironment('disabled')]
    public function test_p14_the_test_command_refuses_to_run_when_the_sdk_is_off(): void
    {
        $this->artisan('mothtrap:test')
            ->expectsOutputToContain('MOTHTRAP_ENABLED is false')
            ->assertExitCode(1);

        self::assertSame([], $this->transport->batches);
    }

    #[DefineEnvironment('urlWithUserInfo')]
    public function test_p14_the_test_command_prints_the_url_without_user_info(): void
    {
        $this->artisan('mothtrap:test')
            ->expectsOutputToContain('Sending to https://mothtrap.test/api/ingest/v1/batch')
            ->doesntExpectOutputToContain('url-password')
            ->assertExitCode(0);
    }

    public function test_p17_an_octane_request_drops_the_pushed_scopes(): void
    {
        $client = $this->client();
        $client->getScope()->setTag('old_request', 'yes');
        $client->pushScope()->setTag('job', 'not popped');
        $this->app['events']->dispatch('Laravel\Octane\Events\RequestReceived');
        $client->popScope();
        $client->captureMessage('next request');

        $event = $this->onlyEvent();

        self::assertArrayNotHasKey('tags', $event);
    }
}
