<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use LogicException;
use Mothtrap\Laravel\ClientFactory;
use Mothtrap\Laravel\Facades\Mothtrap;
use Mothtrap\Laravel\Tests\Fixtures\CountBreadcrumbs;
use Mothtrap\Laravel\Tests\Fixtures\ScriptedJob;
use Mothtrap\Options;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * The keys of config/mothtrap.php that decide what the app reports.
 */
final class ReportRulesTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        ScriptedJob::reset();
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
    }

    protected function defineRoutes($router): void
    {
        Route::get('/up', static fn() => throw new RuntimeException('up'));
        Route::get('/orders', static fn() => throw new RuntimeException('orders'));
        Route::post('/livewire/update', static fn() => throw new RuntimeException('component'));
    }

    protected function rules($app): void
    {
        $this->override($app, [
            'mothtrap.min_level' => 'warning',
            'mothtrap.ignore_messages' => ['gone away', '/^noise/i'],
            'mothtrap.ignore_transactions' => ['GET /up', 'livewire counter', '*ScriptedJob'],
            'mothtrap.ignore_loggers' => ['audit*', 'single'],
            'mothtrap.tags' => ['region' => 'mx'],
            'logging.channels.audit' => ['driver' => 'mothtrap', 'level' => 'debug', 'name' => 'audit.log'],
            'logging.channels.single' => ['driver' => 'stack', 'name' => 'single', 'channels' => ['mothtrap']],
            'logging.channels.mothtrap' => ['driver' => 'mothtrap', 'level' => 'debug'],
        ]);
    }

    #[DefineEnvironment('rules')]
    public function test_the_rules_apply_to_the_log_channel_and_to_the_exception_handler(): void
    {
        Log::info('too low');
        Log::error('MySQL server has gone away');
        Log::channel('audit')->error('audit');
        Log::channel('single')->error('single');
        report(new RuntimeException('Noise'));
        self::assertSame([], $this->sentEvents());

        Log::error('kept');
        $event = $this->onlyEvent();
        self::assertSame('kept', $event['message']['formatted']);
        self::assertSame(['region' => 'mx'], $event['tags']);
    }

    #[DefineEnvironment('rules')]
    public function test_the_transaction_of_a_request_a_component_and_a_job_counts(): void
    {
        $this->get('/up')->assertStatus(500);
        $body = ['components' => [['snapshot' => json_encode(['memo' => ['name' => 'counter']])]]];
        $this->postJson('/livewire/update', $body, ['X-Livewire' => '1'])->assertStatus(500);
        ScriptedJob::$scripts['throws'] = static fn() => throw new RuntimeException('job');
        try {
            ScriptedJob::dispatch('throws');
            self::fail('The job did not throw.');
        } catch (RuntimeException $error) {
            report($error);
        }
        self::assertSame([], $this->sentEvents());

        $this->get('/orders')->assertStatus(500);
        self::assertSame('GET /orders', $this->onlyEvent()['transaction']);
    }

    protected function debug($app): void
    {
        $this->override($app, ['mothtrap.debug' => true, 'mothtrap.min_level' => 'error', 'mothtrap.logger' => [LogLines::class, 'add']]);
    }

    #[DefineEnvironment('debug')]
    public function test_debug_writes_the_cause(): void
    {
        LogLines::$lines = [];
        Log::warning('private text');

        self::assertSame([], $this->sentEvents());
        self::assertCount(1, LogLines::$lines);
        self::assertStringContainsString('min_level', LogLines::$lines[0]);
        self::assertStringNotContainsString('private', LogLines::$lines[0]);
    }

    public function test_the_level_of_the_app_is_the_level_of_the_event(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);
        self::assertInstanceOf(Handler::class, $handler);
        $handler->level(LogicException::class, 'notice');
        report(new LogicException('low'));
        report(new RuntimeException('normal'));

        self::assertSame(['info', 'error'], array_column($this->sentEvents(), 'level'));
    }

    public function test_report_in_a_catch_block_is_handled(): void
    {
        $handled = fn(): array => array_map(static fn(array $event): bool => $event['exceptions'][0]['mechanism']['handled'], $this->sentEvents());
        report(new RuntimeException('a'));
        report_if(true, new RuntimeException('b'));
        rescue(static fn() => throw new RuntimeException('c'));
        self::assertSame([true, true, true], $handled());

        $this->transport->batches = [];
        $this->get('/orders')->assertStatus(500);
        $this->app->make(ExceptionHandler::class)->report(new RuntimeException('d'));
        self::assertSame([false, false], $handled());
    }

    protected function moreOptions($app): void
    {
        $this->override($app, [
            'mothtrap.dist' => '42',
            'mothtrap.context_lines' => 1,
            'mothtrap.include_frame_vars' => true,
            'mothtrap.compress' => false,
            'mothtrap.scrub' => false,
            'mothtrap.scrub_allow' => ['code'],
            'mothtrap.before_breadcrumb' => CountBreadcrumbs::class,
        ]);
    }

    #[DefineEnvironment('moreOptions')]
    public function test_the_config_gives_all_the_options_to_the_core(): void
    {
        $options = $this->client()->options;
        self::assertSame(['42', 1, true, false, false, ['code']], [$options->dist, $options->contextLines, $options->includeFrameVars, $options->compress, $options->scrub, $options->scrubAllow]);

        Mothtrap::addBreadcrumb('keep');
        Mothtrap::addBreadcrumb('drop');
        Log::error('x');
        self::assertSame(['keep (seen)'], array_column($this->onlyEvent()['breadcrumbs'], 'message'));
    }

    public function test_an_old_config_gets_the_defaults(): void
    {
        $old = ['url' => 'http://mothtrap.test', 'key' => 'mts_0123456789abcdef0123456789abcdef', 'min_level' => null, 'compress' => null];
        $options = new Options(ClientFactory::options($this->app, $old));
        $default = new Options(['release' => null]);

        foreach (['minLevel', 'debug', 'tags', 'scrub', 'compress', 'contextLines', 'includeFrameVars', 'scrubAllow', 'dist', 'timeout', 'maxBufferItems', 'sampleRate', 'requestBody', 'mode'] as $name) {
            self::assertSame($default->{$name}, $options->{$name}, $name);
        }
        self::assertTrue($options->ignoreMessages->isEmpty());
    }

    public function test_the_config_file_has_each_key_that_has_an_effect(): void
    {
        $config = require dirname(__DIR__) . '/config/mothtrap.php';

        self::assertSame([], ClientFactory::keysWithNoEffect($config));
        self::assertSame([], ClientFactory::keysWithNoEffect(require __DIR__ . '/Fixtures/rustybar-config-0.1.php'));
    }

    /**
     * @return iterable<string, array{array<mixed>, list<string>}>
     */
    public static function keys(): iterable
    {
        yield 'a typing error' => [['ignore_mesages' => [], 'url' => ''], ['ignore_mesages']];
        yield 'an option that Laravel replaces' => [['error_types' => E_ALL, 'collect_request' => true], ['error_types', 'collect_request']];
        yield 'a list' => [['x'], ['0']];
    }

    /**
     * @param  array<mixed>  $config
     * @param  list<string>  $expected
     */
    #[DataProvider('keys')]
    public function test_the_package_finds_a_key_with_no_effect(array $config, array $expected): void
    {
        self::assertSame($expected, ClientFactory::keysWithNoEffect($config));
    }

    public function test_an_unknown_key_gives_one_log_line_and_the_sdk_stays_on(): void
    {
        $this->app['config']->set('mothtrap.ignore_mesages', ['x']);
        $this->app['config']->set('mothtrap.tagz', []);
        $file = (string) tempnam(sys_get_temp_dir(), 'mothtrap');
        $old = (string) ini_set('error_log', $file);
        try {
            $client = ClientFactory::make($this->app);
        } finally {
            ini_set('error_log', $old);
        }
        $log = (string) file_get_contents($file);
        unlink($file);

        self::assertTrue($client->isEnabled());
        self::assertSame(1, substr_count($log, "\n"));
        self::assertStringContainsString('ignore_mesages, tagz', $log);
    }

    protected function strictLevel($app): void
    {
        $this->override($app, ['mothtrap.min_level' => 'fatal', 'mothtrap.ignore_messages' => ['test']]);
    }

    #[DefineEnvironment('strictLevel')]
    public function test_the_test_command_sends_with_strict_rules(): void
    {
        $this->artisan('mothtrap:test');

        self::assertCount(2, $this->transport->events());
    }

    public function test_the_failure_of_a_job_has_the_level_of_the_app(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);
        self::assertInstanceOf(Handler::class, $handler);
        $handler->level(LogicException::class, 'critical');
        ScriptedJob::$scripts['fails'] = static function (ScriptedJob $job): void {
            self::assertInstanceOf(SyncJob::class, $job->job);
            $job->fail(new LogicException('failed'));
        };
        ScriptedJob::dispatch('fails');

        self::assertSame('critical', $this->onlyEvent()['level']);
    }

    public function test_the_request_of_the_app_can_be_another_object(): void
    {
        $this->client()->resolveTransactionUsing(static fn(): string => 'x');
        $this->app->instance('request', Request::create('/x'));
        Log::error('no route');

        self::assertArrayNotHasKey('transaction', $this->onlyEvent());
    }
}

final class LogLines
{
    /** @var list<string> */
    public static array $lines = [];

    public function add(string $line): void
    {
        self::$lines[] = $line;
    }
}
