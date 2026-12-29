<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Exception;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema as Tables;
use LogicException;
use Mothtrap\Laravel\Facades\Mothtrap;
use Mothtrap\Laravel\Integrations\SqlText;
use Mothtrap\Laravel\Logging\ExceptionText;
use Mothtrap\Laravel\Tests\Fixtures\ScriptedJob;
use Mothtrap\Scope;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * The data that the app gives to its own log is in the event, and the secrets
 * in it are not.
 */
final class AppContextTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        ScriptedJob::reset();
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('queue.default', 'database');
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    private function handler(): Handler
    {
        $handler = $this->app->make(ExceptionHandler::class);
        self::assertInstanceOf(Handler::class, $handler);

        return $handler;
    }

    /**
     * @param  mixed  $context
     */
    private static function error(mixed $context): Exception
    {
        return new class ($context) extends Exception {
            public function __construct(private readonly mixed $context)
            {
                parent::__construct('with a context');
            }

            public function context(): mixed
            {
                return $this->context instanceof Exception ? throw $this->context : $this->context;
            }
        };
    }

    public function test_the_context_of_an_exception_is_in_the_event(): void
    {
        $this->handler()->buildContextUsing(static fn(): array => ['tenant' => 'acme']);
        report(self::error(['order_id' => 7, 'api_token' => 'abc', 'note' => 'x (Connection: mysql, SQL: select 1)']));

        self::assertEquals(
            ['order_id' => 7, 'api_token' => '[Filtered]', 'note' => 'x', 'tenant' => 'acme'],
            $this->onlyEvent()['extra']['exception_context'],
        );
    }

    public function test_the_context_is_also_there_with_a_handler_around_the_handler(): void
    {
        $inner = $this->handler();
        $this->app->instance(ExceptionHandler::class, new class ($inner) implements ExceptionHandler {
            public function __construct(private readonly ExceptionHandler $inner) {}

            public function report(\Throwable $e): void
            {
                $this->inner->report($e);
            }

            public function shouldReport(\Throwable $e): bool
            {
                return $this->inner->shouldReport($e);
            }

            public function render($request, \Throwable $e)
            {
                return $this->inner->render($request, $e);
            }

            public function renderForConsole($output, \Throwable $e): void {}
        });
        $error = self::error(['order_id' => 7]);
        $inner->level($error::class, 'warning');
        report($error);
        $event = $this->onlyEvent();

        self::assertSame(['order_id' => 7], $event['extra']['exception_context']);
        self::assertSame('warning', $event['level']);
        self::assertTrue($event['exceptions'][0]['mechanism']['handled']);
    }

    /**
     * About 2.4 MB of JSON, inside all the limits of the serializer.
     *
     * @return array<string, array<string, string>>
     */
    private static function twoMegabytes(): array
    {
        $rows = [];
        for ($i = 0; $i < 80; $i++) {
            for ($j = 0; $j < 30; $j++) {
                $rows['r' . $i]['c' . $j] = str_repeat('x', 1000);
            }
        }

        return $rows;
    }

    public function test_a_large_context_costs_no_event_and_no_data_of_the_app(): void
    {
        Context::add('documents', self::twoMegabytes());
        Mothtrap::configureScope(static fn(Scope $scope): Scope => $scope->setExtra('order', ['id' => 42])->setUser(['id' => 7, 'history' => self::twoMegabytes()]));
        report(self::error(['rows' => self::twoMegabytes()]));
        $event = $this->onlyEvent();

        self::assertSame(['id' => 42], $event['extra']['order']);
        // The scrubber reads a limited number of characters. It puts "[Truncated]" in
        // place of the other texts, so the event is smaller than its limit.
        foreach ([$event['extra']['exception_context'], $event['contexts']['laravel'], $event['user']['data']['history']] as $data) {
            self::assertStringContainsString('[Truncated]', (string) json_encode($data));
        }
        self::assertArrayHasKey('framework', $event['contexts']);
        self::assertNotEmpty($event['exceptions'][0]['frames'][0]['context']);
    }

    public function test_a_small_exception_context_stays_next_to_a_large_context(): void
    {
        Context::add('documents', self::twoMegabytes());
        Mothtrap::configureScope(static fn(Scope $scope): Scope => $scope->setContext('laravel', ['own' => 1]));
        report(self::error(['order_id' => 7]));
        $event = $this->onlyEvent();

        self::assertSame(['order_id' => 7], $event['extra']['exception_context']);
        self::assertSame(1, $event['contexts']['laravel']['own']);
        self::assertStringContainsString('too large', $event['contexts']['laravel']['documents']);
    }

    public function test_a_cut_does_not_hide_a_secret_from_the_scrubber(): void
    {
        // The text of the database error makes the package copy the data.
        $text = str_repeat('a ', 500) . 'https://bob:PRIVATEPRIVATEPRIVATEPRIVATE@host (Connection: mysql, SQL: select 1)';
        Context::add('url', $text);
        report(self::error(['url' => $text]));

        $event = $this->onlyEvent();
        foreach ([$event['extra']['exception_context']['url'], $event['contexts']['laravel']['url']] as $value) {
            self::assertStringContainsString('a a a', $value);
            self::assertStringNotContainsString('PRI', $value);
        }
    }

    public function test_the_exception_context_takes_no_place_from_the_data_of_the_app(): void
    {
        $error = self::error(['rows' => array_fill(0, 100, array_fill(0, 30, 'row'))]);
        Mothtrap::configureScope(static fn(Scope $scope): Scope => $scope->setExtra('customer', ['id' => 'c-17']));
        Log::error('Import failed', ['exception' => $error, 'order' => ['id' => 991]]);
        $extra = $this->onlyEvent()['extra'];

        self::assertSame(['id' => 991], $extra['order']);
        self::assertSame(['id' => 'c-17'], $extra['customer']);
        self::assertSame('Import failed', $extra['log_message']);
        self::assertSame('row', $extra['exception_context']['rows'][0][0]);
    }

    public function test_a_context_that_throws_or_is_no_array_loses_no_event(): void
    {
        foreach ([new LogicException('broken'), 'text', null, []] as $context) {
            Log::error('x', ['exception' => self::error($context)]);
        }
        $events = $this->sentEvents();

        self::assertCount(4, $events);
        foreach ($events as $event) {
            self::assertArrayNotHasKey('exception_context', $event['extra']);
        }
    }

    public function test_a_very_large_context_has_the_limits_of_the_sdk(): void
    {
        $cycle = ['name' => 'a'];
        $cycle['self'] = &$cycle;
        report(self::error(['cycle' => $cycle, 'text' => str_repeat('x', 10_000_000)] + array_fill(0, 100_000, 'row')));
        $context = $this->onlyEvent()['extra']['exception_context'];

        self::assertLessThanOrEqual(101, count($context));
        self::assertLessThan(1100, strlen($context['text']));
    }

    public function test_the_visible_data_of_the_context_facade_is_in_the_event(): void
    {
        Context::add('trace_id', 'abc');
        Context::add('api_token', 'abc');
        Context::addHidden('customer', 'hidden value');
        $this->client()->getScope()->setContext('laravel', ['mine' => 1]);
        Log::error('x');
        $event = $this->onlyEvent();

        self::assertEquals(['trace_id' => 'abc', 'api_token' => '[Filtered]', 'mine' => 1], $event['contexts']['laravel']);
        self::assertStringNotContainsString('hidden value', (string) json_encode($event));
    }

    public function test_a_queue_job_has_the_data_of_the_context_facade(): void
    {
        $this->jobs();
        Context::add('trace_id', 'from the request');
        Context::addHidden('customer', 'hidden' . ' value');
        ScriptedJob::$scripts['throws'] = static fn() => throw new RuntimeException('job');
        ScriptedJob::dispatch('throws');
        Context::flush();
        $this->app->make('queue.worker')->runNextJob('database', 'default', new WorkerOptions(maxTries: 1));
        $event = $this->onlyEvent();

        self::assertInstanceOf(Worker::class, $this->app->make('queue.worker'));
        self::assertSame(['trace_id' => 'from the request'], $event['contexts']['laravel']);
        self::assertFalse($event['exceptions'][0]['mechanism']['handled']);
        self::assertStringNotContainsString('hidden' . ' value', (string) json_encode($event));
    }

    private function jobs(): void
    {
        Tables::create('jobs', static function ($table): void {
            $table->bigIncrements('id');
            $table->string('queue');
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        $this->app['config']->set('queue.failed.driver', 'null');
    }

    protected function off($app): void
    {
        $this->override($app, ['mothtrap.send_app_context' => false]);
    }

    #[DefineEnvironment('off')]
    public function test_one_option_turns_the_data_off(): void
    {
        Context::add('trace_id', 'abc');
        report(self::error(['order_id' => 7]));
        $event = $this->onlyEvent();

        self::assertArrayNotHasKey('laravel', $event['contexts']);
        self::assertArrayNotHasKey('extra', $event);
    }

    public function test_the_text_of_a_log_line_with_an_exception_is_in_the_event(): void
    {
        Log::error('Import of order 7 failed (Connection: mysql, SQL: select 1)', ['exception' => new RuntimeException('bad row'), 'row' => 7]);
        Log::error('same', ['exception' => new RuntimeException('same')]);
        Log::error('mine', ['exception' => new RuntimeException('x'), 'log_message' => 'of the app']);
        [$event, $same, $own] = $this->sentEvents();

        self::assertSame(['row' => 7, 'log_message' => 'Import of order 7 failed'], $event['extra']);
        self::assertArrayNotHasKey('extra', $same);
        self::assertSame(['log_message' => 'of the app'], $own['extra']);
    }

    /**
     * The text of a stack with zend.exception_ignore_args=Off.
     */
    private const STACK = "#0 /app/a.php(12): Shop\\Login->check('ana', 's3cret-1', Array)\n#1 [internal function]: {closure:Shop\\x():3}('s3cret-2')\n#2 /app/b.php(3): login('s3cret-3 (x): y')\n#3 {main}";

    public function test_a_stack_in_a_text_has_no_arguments(): void
    {
        $text = "RuntimeException: x in /app/a.php:12\nStack trace:\n" . self::STACK;
        Log::warning('A breadcrumb ' . self::STACK, ['trace' => self::STACK]);
        Log::error('Login failed', ['exception' => $text, 'deep' => ['trace' => self::STACK]]);
        Log::error('Failed: ' . self::STACK, ['order' => 7]);
        Log::error('Failed: {trace}', ['trace' => self::STACK]);
        Log::error('Failed: ' . self::STACK, ['exception' => new RuntimeException(self::STACK)]);
        Mothtrap::captureMessage('x', fields: ['tags' => ['trace' => substr(self::STACK, 0, 80)]]);
        $events = $this->sentEvents();

        self::assertCount(6, $events);
        self::assertStringNotContainsString('s3' . 'cret', (string) json_encode($events));
        self::assertSame("Failed: #0 /app/a.php(12): Shop\\Login->check()\n#1 [internal function]: {closure:Shop\\x():3}()\n#2 /app/b.php(3): login()\n#3 {main}", $events[2]['message']['formatted']);
        self::assertStringContainsString('RuntimeException: x', $events[1]['extra']['exception']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function normalTexts(): iterable
    {
        yield 'an order' => ['Order #5 (3): paid (cash)'];
        yield 'a list' => ["#1 first (a)\n#2 second (b): c(d)"];
        yield 'a stack with no arguments' => ["#0 /app/a.php(12): login()\n#1 {main}"];
    }

    #[DataProvider('normalTexts')]
    public function test_a_normal_text_stays(string $text): void
    {
        self::assertSame($text, ExceptionText::withoutArguments($text));
    }

    public function test_a_hostile_text_costs_little(): void
    {
        // The time of the processor. A busy computer does not change it much.
        $seconds = static function (): float {
            $usage = (array) getrusage();

            return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6;
        };
        $started = $seconds();
        foreach (['#1 ', '#1 a(1): ', '#1 (1): {', '#1 x(1): a{b}'] as $part) {
            ExceptionText::withoutArguments('): ' . str_repeat($part, intdiv(8192, strlen($part))));
        }
        ExceptionText::hasCalls(str_repeat('#1', 5_000_000) . '): ');

        self::assertLessThan(0.5, $seconds() - $started);
    }

    public function test_a_forged_text_cannot_select_a_line_of_a_config_file(): void
    {
        $folder = sys_get_temp_dir() . '/mothtrap-config-' . bin2hex(random_bytes(6));
        mkdir($folder . '/real', 0o700, true);
        symlink($folder . '/real', $folder . '/link');
        file_put_contents($folder . '/real/services.php', "<?php\nreturn ['value' => 'plain-value'];\n");
        $this->app->useConfigPath($folder . '/link');
        try {
            require $folder . '/link/services.php';
            foreach (['real', 'link'] as $name) {
                Log::error("hi in {$folder}/{$name}/services.php:2\nStack trace:\n#0 {main}");
                Log::error('hi in ' . __FILE__ . ":2\nStack trace:\n#0 {$folder}/{$name}/services.php(2): x()\n#1 {main}");
            }
            $events = $this->sentEvents();
            Log::error('hi in ' . __FILE__ . ":2\nStack trace:\n#0 {main}");
            $all = $this->sentEvents();
        } finally {
            unlink($folder . '/link');
            unlink($folder . '/real/services.php');
            rmdir($folder . '/real');
            rmdir($folder);
        }

        self::assertCount(4, $events);
        self::assertStringNotContainsString('plain-value', (string) json_encode($events));
        self::assertSame([], array_column($events, 'stacktrace'));
        self::assertArrayHasKey('stacktrace', $all[4]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function distinctQueries(): iterable
    {
        yield 'a comment' => ['select * from "users" where "a" is distinct /* c */ from "SECRET"'];
        yield 'two comments' => ['select * from "users" where "a" is distinct/* c *//* d */from "SECRET"'];
        yield 'a line comment' => ["select * from \"users\" where \"a\" is distinct -- c\n from \"SECRET\""];
        yield 'a comment after from' => ['select * from "users" where "a" is not distinct from /* c */ "SECRET"'];
        yield 'a value in the comment' => ['select * from "users" where "a" is distinct /* SECRET */ from "b"'];
    }

    #[DataProvider('distinctQueries')]
    public function test_sqlite_keeps_no_value_after_distinct_from(string $sql): void
    {
        self::assertStringNotContainsString('SECRET', (string) SqlText::withoutValues($sql, 'sqlite'));
    }

    public function test_the_user_fields_of_the_app_are_in_the_event(): void
    {
        $this->client()->getScope()->setUser(['id' => 7, 'plan' => 'pro', 'last_error' => 'x (Connection: mysql, SQL: select "SECRET")']);
        Log::error('x');

        self::assertSame(['id' => '7', 'data' => ['plan' => 'pro', 'last_error' => 'x']], $this->onlyEvent()['user']);
    }
}
