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
use Mothtrap\Client;
use Mothtrap\Laravel\ClientFactory;
use Mothtrap\Laravel\Facades\Mothtrap;
use Mothtrap\Laravel\MothtrapManager;
use Mothtrap\Laravel\Tests\Fixtures\CountBreadcrumbs;
use Mothtrap\Laravel\Tests\Fixtures\ScriptedJob;
use Mothtrap\Options;
use Mothtrap\Scope;
use Mothtrap\Transport\TransportInterface;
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
            'mothtrap.scrub_allow' => ['cookie_consent'],
            'mothtrap.before_breadcrumb' => CountBreadcrumbs::class,
        ]);
    }

    #[DefineEnvironment('moreOptions')]
    public function test_the_config_gives_all_the_options_to_the_core(): void
    {
        $options = $this->client()->options;
        self::assertSame(['42', 1, true, false, false, ['cookie_consent']], [$options->dist, $options->contextLines, $options->includeFrameVars, $options->compress, $options->scrub, $options->scrubAllow]);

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

    protected function channels($app): void
    {
        LogLines::$lines = [];
        $this->override($app, [
            'mothtrap.debug' => true,
            'mothtrap.logger' => [LogLines::class, 'add'],
            'mothtrap.ignore_loggers' => ['payments', 'billing', 'plain', 'named'],
            // The same config as the channel mothtrap, and no name.
            'logging.channels.payments' => ['driver' => 'mothtrap', 'level' => 'warning'],
            'logging.channels.invoices' => ['driver' => 'stack', 'channels' => 'payments'],
            'logging.channels.billing' => ['driver' => 'stack', 'channels' => ['invoices', 'mothtrap']],
            'logging.channels.named' => ['driver' => 'stack', 'name' => 'named', 'channels' => ['mothtrap']],
            'logging.channels.plain' => ['driver' => 'stack', 'channels' => ['null']],
        ]);
    }

    #[DefineEnvironment('channels')]
    public function test_ignore_loggers_knows_the_key_of_a_channel_with_no_name(): void
    {
        self::assertCount(1, LogLines::$lines);
        self::assertStringContainsString("'name' => 'billing'", LogLines::$lines[0]);
        LogLines::$lines = [];

        Log::channel('payments')->error('a');
        Log::channel('invoices')->error('b');
        Log::channel('named')->error('c');
        self::assertSame([], $this->sentEvents());
        self::assertCount(3, LogLines::$lines);

        Log::channel('mothtrap')->error('kept 1');
        Log::error('kept 2');
        // A stack with no name: the line of the setup told the developer.
        Log::channel('billing')->error('kept 3');
        self::assertSame(['kept 1', 'kept 2', 'kept 3'], array_map(static fn(array $event): string => $event['message']['formatted'], $this->sentEvents()));
    }

    protected function environmentName($app): void
    {
        LogLines::$lines = [];
        $this->override($app, ['mothtrap.logger' => [LogLines::class, 'add'], 'mothtrap.ignore_loggers' => ['testing', 'stack']]);
    }

    #[DefineEnvironment('environmentName')]
    public function test_the_name_of_the_environment_is_the_logger_of_a_stack_with_no_name(): void
    {
        Log::error('ignored');

        self::assertSame([], $this->sentEvents());
        self::assertSame([], LogLines::$lines);
    }

    #[DefineEnvironment('channels')]
    public function test_debug_writes_no_line_for_an_exception_that_arrived(): void
    {
        LogLines::$lines = [];
        $error = new RuntimeException('arrives');
        report($error);
        Log::channel('payments')->error('arrives', ['exception' => $error]);
        Log::channel('named')->error('arrives', ['exception' => $error]);

        self::assertSame('arrives', $this->onlyEvent()['exceptions'][0]['message']);
        self::assertSame([], LogLines::$lines);
    }

    /**
     * @return iterable<string, array{string, mixed, string, mixed}>
     */
    public static function wrongValues(): iterable
    {
        yield 'an empty number' => ['context_lines', '', 'contextLines', 5];
        yield 'a text for a number' => ['timeout', 'fast', 'timeout', 2.0];
        yield 'a name that does not exist' => ['mode', 'fast', 'mode', 'auto'];
        yield 'a list for a text' => ['environment', ['a'], 'environment', 'production'];
        yield 'an object for a list' => ['scrub_allow', new \stdClass(), 'scrubAllow', []];
        yield 'an empty scrub' => ['scrub', '', 'scrub', true];
        yield 'a scrub that is not a boolean' => ['scrub', 'maybe', 'scrub', true];
        yield 'a class that does not exist' => ['before_breadcrumb', 'App\Missing', 'beforeBreadcrumb', null];
        yield 'a service that does not exist' => ['http_client', 'missing.service', 'httpClient', null];
        yield 'a service of another type' => ['state_store', new \stdClass(), 'stateStore', null];
        yield 'a release that fails' => ['release', static fn() => throw new RuntimeException('no git'), 'release', null];
    }

    #[DataProvider('wrongValues')]
    public function test_a_wrong_value_keeps_the_default_and_the_sdk_stays_on(string $key, mixed $value, string $property, mixed $default): void
    {
        $lines = self::errorLog(function () use ($key, $value, $property, $default): void {
            // The other options keep their values.
            $config = [$key => $value, 'dist' => '42'] + (array) $this->app['config']->get('mothtrap');
            $this->app['config']->set('mothtrap', $config);
            $client = ClientFactory::make($this->app);

            self::assertTrue($client->isEnabled());
            self::assertSame($default, $client->options->{$property});
            self::assertSame('42', $client->options->dist);
            self::assertNotNull($client->captureMessage('x'));
        });

        self::assertCount(1, $lines, implode("\n", $lines));
        self::assertStringContainsString("[mothtrap] The value of {$key} in config/mothtrap.php is not valid, so the default applies", $lines[0]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function offCauses(): iterable
    {
        yield 'enabled' => [['enabled' => false], 'the option enabled is false'];
        yield 'a config that is not valid' => [['scrub_fields' => new \stdClass()], 'the configuration in config/mothtrap.php is not valid'];
        yield 'a service that fails' => [['before_send' => ['missing.service', 'run']], 'the SDK failed to start'];
        yield 'no key' => [['key' => null], 'the option url or the option key is empty'];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    #[DataProvider('offCauses')]
    public function test_debug_tells_the_real_cause_when_the_sdk_is_off(array $config, string $cause): void
    {
        $lines = self::errorLog(function () use ($config): void {
            foreach ($config + ['debug' => true] as $key => $value) {
                $this->app['config']->set('mothtrap.' . $key, $value);
            }
            $this->app->offsetUnset(TransportInterface::class);
            $manager = new MothtrapManager(ClientFactory::make($this->app));
            $this->app->instance(MothtrapManager::class, $manager);
            $this->app->instance(Client::class, $manager->client());

            // One line for the exception, and Laravel also logs it.
            report(new RuntimeException('private'));
            Log::warning('private');
            Log::info('below the level of the channel');
        });
        $drops = preg_grep('/did not go out/', $lines);

        self::assertIsArray($drops);
        self::assertCount(2, $drops);
        foreach ($drops as $line) {
            self::assertStringContainsString($cause, $line);
        }
        self::assertStringNotContainsString('private', implode("\n", $drops));
    }

    /**
     * @param  \Closure(): void  $run
     * @return list<string>
     */
    private static function errorLog(\Closure $run): array
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'mothtrap');
        $old = (string) ini_set('error_log', $file);
        try {
            $run();
        } finally {
            ini_set('error_log', $old);
            $log = (string) file_get_contents($file);
            unlink($file);
        }

        return explode("\n", trim($log));
    }

    public function test_null_keeps_the_sdk_off_when_the_environment_has_the_values(): void
    {
        putenv('MOTHTRAP_URL=https://errors.example.com');
        putenv('MOTHTRAP_KEY=mts_0123456789abcdef0123456789abcdef');
        putenv('MOTHTRAP_DEBUG=true');
        try {
            foreach ([['url' => null, 'key' => null, 'debug' => null], ['url' => '', 'key' => ''], []] as $config) {
                $options = new Options(ClientFactory::options($this->app, $config));
                self::assertSame([null, null, false], [$options->url, $options->key, $options->debug]);
            }
        } finally {
            putenv('MOTHTRAP_URL');
            putenv('MOTHTRAP_KEY');
            putenv('MOTHTRAP_DEBUG');
        }
    }

    #[DefineEnvironment('rules')]
    public function test_the_request_of_the_app_can_be_another_object(): void
    {
        foreach (['/up', '/orders'] as $path) {
            // Octane binds a new request, and the event RouteMatched can come later.
            $request = Request::create($path);
            $route = Route::getRoutes()->match($request);
            $request->setRouteResolver(static fn(): \Illuminate\Routing\Route => $route);
            $this->app->instance('request', $request);
            Log::error($path);
        }
        $event = $this->onlyEvent();
        self::assertSame(['GET /orders', '/orders'], [$event['transaction'], $event['message']['formatted']]);

        // With no route, the transaction of the scope counts.
        $this->transport->batches = [];
        $this->app->instance('request', Request::create('/x'));
        Mothtrap::configureScope(static fn(Scope $scope): Scope => $scope->setTransaction('GET /up'));
        Log::error('no route');
        self::assertSame([], $this->sentEvents());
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
