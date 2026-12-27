<?php

declare(strict_types=1);

// The Laravel driver of the contract suite. It runs one scenario in a small
// Laravel app made by Orchestra Testbench. The Testbench app loads the
// service provider that the package declares for auto-discovery.
//
//   php contract/drivers/laravel/run.php laravel-12 exception_basic

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Mothtrap\Client;
use Mothtrap\Laravel\ClientFactory;
use Mothtrap\Laravel\Facades\Mothtrap;
use Mothtrap\Options;
use Mothtrap\Transport\MemoryStateStore;
use Orchestra\Testbench\Foundation\Application as Testbench;

$driver = $argv[1] ?? '';
$scenario = $argv[2] ?? '';

// The package keeps the outage pause in the temporary folder. Each run gets a
// new one, so it never sees the pause of an earlier run. The child processes
// of a run share it. PHP reads TMPDIR one time, so this comes first.
if (getenv('MOTHTRAP_DRIVER_FOLDER') === false) {
    $folder = '/tmp/mothtrap-contract-' . bin2hex(random_bytes(8));
    mkdir($folder, 0o700);
    putenv('MOTHTRAP_DRIVER_FOLDER=' . $folder);
    putenv('TMPDIR=' . $folder);
    register_shutdown_function(static function () use ($folder): void {
        // The SDK sends at shutdown too. So this function runs after it.
        register_shutdown_function(static function () use ($folder): void {
            $paths = [...glob($folder . '/*/*') ?: [], ...glob($folder . '/*') ?: [], $folder];
            array_map(static fn(string $path): bool => is_dir($path) ? rmdir($path) : unlink($path), $paths);
        });
    });
}
require __DIR__ . '/../' . basename($driver) . '/vendor/autoload.php';

final class FirstJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        Mothtrap::addBreadcrumb('first-job-crumb', 'app');

        throw new RuntimeException('FirstJob failed');
    }
}

final class SecondJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        throw new RuntimeException('SecondJob failed');
    }
}

function env_set(string $name, string $value): void
{
    putenv($name . '=' . $value);
    $_ENV[$name] = $_SERVER[$name] = $value;
}

// The settings of the scenario. The config file of the package reads them.
env_set('APP_ENV', 'production');
$pause = getenv('MOTHTRAP_OUTAGE_PAUSE_MS');
env_set('MOTHTRAP_KEY', (string) getenv('MOTHTRAP_SERVER_KEY'));
$errorLog = tempnam(sys_get_temp_dir(), 'mothtrap-driver-');
ini_set('error_log', (string) $errorLog);
match ($scenario) {
    'pii_server_scrub' => env_set('MOTHTRAP_REQUEST_BODY', 'always'),
    'invalid_key' => env_set('MOTHTRAP_KEY', (string) getenv('MOTHTRAP_DISABLED_SERVER_KEY')),
    default => null,
};

$app = Testbench::create(
    resolvingCallback: static function ($app) use ($scenario, $pause): void {
        $app->booting(static function () use ($app, $scenario, $pause): void {
            $config = $app['config'];
            if ($pause !== false) {
                $config->set('mothtrap.outage_pause', (int) $pause / 1000);
            }
            $config->set('app.debug', false);
            $config->set('cache.default', 'array');
            $config->set('database.default', 'testing');
            $config->set('logging.default', 'stack');
            $config->set('logging.channels.stack', ['driver' => 'stack', 'channels' => ['mothtrap'], 'ignore_exceptions' => false]);
            $config->set('logging.channels.mothtrap', ['driver' => 'mothtrap', 'level' => $scenario === 'log_levels' ? 'debug' : 'warning']);
            if ($scenario === 'user_opt_in') {
                $config->set('logging.channels.mothtrap.user', ['id', 'email']);
            }
            $config->set('queue.default', 'database');
            $config->set('queue.connections.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
            $config->set('queue.failed.driver', 'null');
        });
    },
    options: ['extra' => [
        'providers' => [\Mothtrap\Laravel\MothtrapServiceProvider::class],
        'aliases' => ['Mothtrap' => Mothtrap::class],
    ]],
);

$output = ['ok' => true, 'laravel' => $app->version()];

Route::get('/contract/basic', static function (): never {
    throw new RuntimeException('contract exception_basic');
});
Route::post('/contract/request', static function (): never {
    throw new RuntimeException('contract request');
})->name('contract.request');
Artisan::command('contract:fail', function (): never {
    throw new RuntimeException('contract console_command');
});

function driver_http(Request $request): void
{
    $kernel = app(HttpKernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
}

function contract_fail(string $message): never
{
    throw new RuntimeException($message);
}

function driver_user(): GenericUser
{
    return new GenericUser(['id' => 42, 'email' => 'ana@example.com', 'name' => 'Ana', 'password' => 'x', 'remember_token' => null]);
}

function driver_flush(): void
{
    app(Client::class)->flush();
}

/**
 * Sends each message with one capture and one flush.
 */
function driver_send(string ...$messages): void
{
    foreach ($messages as $message) {
        Mothtrap::captureMessage($message);
        driver_flush();
    }
}

/**
 * Captures messages, then flushes one time.
 *
 * @return array{captured: int, app_ms: int}
 */
function driver_capture_many(int $count): array
{
    $started = hrtime(true);
    for ($n = 1; $n <= $count; $n++) {
        Mothtrap::captureMessage('Limit ' . $n);
    }
    driver_flush();

    return ['captured' => $count, 'app_ms' => intdiv(hrtime(true) - $started, 1_000_000)];
}

function driver_wait_for_the_pause(): void
{
    usleep(((int) getenv('MOTHTRAP_OUTAGE_PAUSE_MS') + 500) * 1000);
}

/**
 * Starts one app for each message, all at the same time.
 */
function driver_send_from_processes(string $driver, string ...$messages): void
{
    $processes = [];
    foreach ($messages as $message) {
        $process = proc_open([PHP_BINARY, __FILE__, $driver, '__shared_process', $message], [1 => STDERR], $pipes);
        if ($process === false) {
            throw new RuntimeException('Cannot start a process.');
        }
        $processes[] = $process;
    }
    $codes = array_map(proc_close(...), $processes);
    if (array_filter($codes) !== []) {
        throw new RuntimeException('A process failed. The exit codes are ' . implode(', ', $codes) . '.');
    }
}

$pausedSteps = static function () use (&$output): void {
    driver_send('outage first');
    $started = hrtime(true);
    driver_send('outage paused 1', 'outage paused 2', 'outage paused 3');
    $output['paused_ms'] = intdiv(hrtime(true) - $started, 1_000_000);
};

$recoverySteps = static function (): void {
    driver_send('outage first', 'outage paused 1');
    driver_wait_for_the_pause();
    driver_send('outage back 1', 'outage back 2', 'outage back 3');
};

$scenarios = [
    'exception_basic' => static fn() => driver_http(Request::create('/contract/basic')),
    'handled_exception' => static function (): void {
        try {
            contract_fail('contract handled_exception');
        } catch (RuntimeException $error) {
            Mothtrap::captureException($error);
        }
        driver_flush();
    },
    'exception_chain' => static function (): void {
        report(new LogicException('outer', 0, new RuntimeException('inner')));
        driver_flush();
    },
    'exception_chain_source' => static function () use (&$output): void {
        report(new LogicException('chain_source one', 0, new RuntimeException('chain_source one cause')));
        report(new LogicException('chain_source two', 0, new RuntimeException('chain_source two middle', 0, new InvalidArgumentException('chain_source two root'))));
        report(new RuntimeException('chain_source alone'));
        driver_flush();
        $output['expect'] = ['chains' => [
            ['message' => 'chain_source one', 'sources' => ['previous']],
            ['message' => 'chain_source two', 'sources' => ['previous', 'previous']],
            ['message' => 'chain_source alone', 'sources' => []],
        ]];
    },
    'message_template' => static function (): void {
        Log::error('Order {order} failed', ['order' => 42]);
        driver_flush();
    },
    'log_levels' => static function (): void {
        foreach (['debug', 'info', 'warning', 'error', 'critical', 'emergency'] as $level) {
            Log::log($level, 'A ' . $level . ' record');
        }
        driver_flush();
    },
    'release_environment' => static function (): void {
        Mothtrap::captureMessage('Release check');
        driver_flush();
    },
    'protocol_header' => static function (): void {
        Mothtrap::captureMessage('Protocol check');
        driver_flush();
    },
    'user_default' => static function (): void {
        app('auth')->guard()->setUser(driver_user());
        driver_http(Request::create('/contract/basic'));
    },
    'user_opt_in' => static function (): void {
        app('auth')->guard()->setUser(driver_user());
        driver_http(Request::create('/contract/basic'));
    },
    'request_allow_list' => static function (): void {
        driver_http(Request::create('/contract/request?coupon=summer', 'POST', [], ['session' => 'cookie-value'], [], [
            'HTTP_AUTHORIZATION' => 'Bearer token-value',
            'HTTP_X_CUSTOM' => 'custom',
            'HTTP_ACCEPT' => 'text/html',
            'HTTP_USER_AGENT' => 'contract',
            'CONTENT_TYPE' => 'application/json',
        ], '{"name":"Ana"}'));
    },
    'pii_server_scrub' => static function (): void {
        // The secrets are built from parts, so the source lines of the frames
        // do not hold them.
        [$password, $cookie, $token] = ['hunter2' . '-secret', 'session' . '-secret-cookie', 'secret' . '-auth-token'];
        driver_http(Request::create('/contract/request', 'POST', [], ['session' => $cookie], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'CONTENT_TYPE' => 'application/json',
        ], (string) json_encode(['email' => 'ana@example.com', 'password' => $password])));
    },
    'breadcrumbs_context' => static function (): void {
        Mothtrap::addBreadcrumb('first step', 'app');
        usleep(2000);
        Mothtrap::addBreadcrumb('second step', 'app');
        Mothtrap::configureScope(static fn($scope) => $scope->setTag('contract', 'yes')->setContext('order', ['id' => 7]));
        Mothtrap::captureMessage('Breadcrumbs check');
        driver_flush();
    },
    'dedupe' => static function (): void {
        $last = null;
        for ($i = 0; $i < 10; $i++) {
            try {
                contract_fail('contract dedupe');
            } catch (RuntimeException $error) {
                report($error);
                $last = $error;
            }
        }
        report($last);
        driver_flush();
    },
    'gzip' => static function (): void {
        Mothtrap::configureScope(static fn($scope) => $scope->setExtra('text', str_repeat('x', 1000))->setExtra('more', str_repeat('y', 1000)));
        Mothtrap::captureMessage('Large');
        driver_flush();
    },
    'invalid_key' => static function () use (&$output, $errorLog): void {
        foreach ([1, 2, 3] as $n) {
            Mothtrap::captureMessage('Disabled ' . $n);
            driver_flush();
        }
        $output['sdk_errors'] = substr_count((string) file_get_contents((string) $errorLog), '[mothtrap]');
    },
    'payload_budget' => static function (): void {
        $deep = 'leaf';
        for ($i = 0; $i < 20; $i++) {
            $deep = ['level' . $i => $deep];
        }
        $wide = [];
        for ($i = 0; $i < 2000; $i++) {
            $wide['key' . $i] = str_repeat('v', 2000);
        }
        Mothtrap::configureScope(static fn($scope) => $scope->setExtra('deep', $deep)->setExtra('wide', $wide)->setExtra('long', str_repeat('x', 1_000_000)));
        Mothtrap::captureMessage('Budget');
        driver_flush();
    },
    'fatal_error' => static function () use ($driver): void {
        // A child process uses all its memory. Laravel reports the fatal
        // error at shutdown, and the SDK sends it.
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=64M', '-d', 'display_errors=0', __FILE__, $driver, '__fatal_child'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        proc_close($process);
    },
    '__fatal_child' => static function (): void {
        $data = [];
        while (true) {
            $data[] = str_repeat('x', 1024 * 1024);
        }
    },
    'queue_job' => static function (): void {
        Schema::create('jobs', static function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        dispatch(new FirstJob());
        dispatch(new SecondJob());
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--tries' => 1]);
    },
    'console_command' => static function (): void {
        // The console kernel of Testbench throws the exception, where the
        // kernel of an app reports it. The driver reports it, as the app does.
        try {
            app(ConsoleKernel::class)->call('contract:fail');
        } catch (RuntimeException $error) {
            app(ExceptionHandler::class)->report($error);
        }
        driver_flush();
    },
    'log_no_double' => static function (): void {
        report(new RuntimeException('contract log_no_double'));
        driver_flush();
    },
    'sdk_never_throws' => static function () use (&$output, $app): void {
        $cases = [];
        foreach (['down' => getenv('MOTHTRAP_DOWN_URL'), 'slow' => getenv('MOTHTRAP_URL'), 'html' => getenv('MOTHTRAP_URL')] as $name => $url) {
            $start = microtime(true);
            $ok = true;
            try {
                $config = (array) config('mothtrap');
                $config['url'] = $url;
                $config['mode'] = 'request';
                $options = ClientFactory::options($app, $config);
                $options['logger'] = static function (): void {};
                $options['state_store'] = new MemoryStateStore();
                $client = new Client(new Options($options));
                $client->captureMessage('Never throws ' . $name);
                $client->flush();
            } catch (Throwable) {
                $ok = false;
            }
            $cases[] = ['name' => $name, 'ms' => (int) round((microtime(true) - $start) * 1000), 'ok' => $ok];
        }
        $output['timeout_ms'] = 2000;
        $output['cases'] = $cases;
    },
    'outage_pause' => $pausedSteps,
    'outage_proxy_error' => $pausedSteps,
    'app_path_slow_server' => $pausedSteps,
    'outage_recovery' => $recoverySteps,
    'outage_html_answer' => $recoverySteps,
    'outage_redirect' => $recoverySteps,
    'outage_key_refused' => $recoverySteps,
    'outage_large_answer' => $recoverySteps,
    'outage_retry_after' => $recoverySteps,
    'outage_probe' => static function (): void {
        driver_send('outage first');
        driver_wait_for_the_pause();
        driver_send('outage probe', 'outage paused 1', 'outage paused 2');
    },
    'outage_foreign_refusal' => static function (): void {
        driver_send('outage first', 'outage paused 1');
        driver_wait_for_the_pause();
        driver_send('outage probe', 'outage paused 2');
        driver_wait_for_the_pause();
        driver_send('outage back');
    },
    'outage_shared_pause' => static function () use (&$output, $driver): void {
        $numbers = range(1, 4);
        driver_send_from_processes($driver, 'outage first');
        driver_send_from_processes($driver, ...array_map(static fn(int $n): string => 'outage paused ' . $n, $numbers));
        driver_wait_for_the_pause();
        driver_send_from_processes($driver, ...array_map(static fn(int $n): string => 'outage probe ' . $n, $numbers));
        driver_wait_for_the_pause();
        driver_send_from_processes($driver, 'outage back');
        $output['processes'] = count($numbers);
    },
    '__shared_process' => static function () use ($argv): void {
        driver_send($argv[3]);
    },
    'app_path_single_send' => static function (): void {
        driver_send('Send me one time');
    },
    'app_path_time_limit' => static function () use (&$output): void {
        $output = driver_capture_many(150) + $output;
    },
    'app_path_split_limit' => static function () use (&$output): void {
        $output = driver_capture_many(10) + $output;
    },
];

if (! isset($scenarios[$scenario])) {
    fwrite(STDERR, "Unknown scenario: {$scenario}\n");
    exit(2);
}
$scenarios[$scenario]();
echo json_encode($output, JSON_UNESCAPED_SLASHES) . "\n";
