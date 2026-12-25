<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Auth\GenericUser;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Mothtrap\Laravel\Facades\Mothtrap;
use Mothtrap\Laravel\OldNames;
use Mothtrap\Laravel\Tests\Fixtures\ScriptedJob;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use RuntimeException;

/**
 * The IP address of the client goes out by default, and one option turns it
 * off.
 */
final class ClientAddressTest extends TestCase
{
    private const ADDRESS = '203.0.113.9';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        ScriptedJob::reset();
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
    }

    protected function defineRoutes($router): void
    {
        Route::get('/boom', static fn() => throw new RuntimeException('boom'));
        Route::get('/ok', static fn(): string => 'ok');
        Route::get('/warning', static function (): string {
            Log::warning('in the request');

            return 'ok';
        });
    }

    protected function off($app): void
    {
        $app['config']->set('mothtrap.send_user_ip', false);
    }

    protected function forwarded($app): void
    {
        $app['config']->set('mothtrap.request_headers', ['X-Forwarded-For']);
    }

    protected function hidden($app): void
    {
        $app['config']->set('mothtrap.scrub_fields', ['ip_address']);
    }

    protected function published($app): void
    {
        // An old config cache, and an old published file, do not have the key.
        $app['config']->offsetUnset('mothtrap.send_user_ip');
    }

    /**
     * @param  array<string, string>  $server
     * @return array<mixed>
     */
    private function eventOf(string $path, array $server = []): array
    {
        $this->get($path, $server + ['REMOTE_ADDR' => self::ADDRESS, 'X-Forwarded-For' => '198.51.100.1, 10.0.0.1']);

        return $this->onlyEvent();
    }

    public function test_a_guest_has_only_the_address(): void
    {
        $event = $this->eventOf('/boom');

        self::assertSame(['ip_address' => self::ADDRESS], $event['user']);
        self::assertArrayNotHasKey('X-Forwarded-For', $event['request']['headers']);
    }

    #[DefineEnvironment('published')]
    public function test_a_config_with_no_key_sends_the_address(): void
    {
        self::assertSame(['ip_address' => self::ADDRESS], $this->eventOf('/boom')['user']);
    }

    #[DefineEnvironment('off')]
    public function test_the_option_turns_the_address_off(): void
    {
        self::assertArrayNotHasKey('user', $this->eventOf('/boom'));
    }

    #[DefineEnvironment('off')]
    public function test_with_the_option_off_a_user_has_only_the_id(): void
    {
        $this->actingAs(new GenericUser(['id' => 42]));

        self::assertSame(['id' => '42'], $this->eventOf('/boom')['user']);
    }

    public function test_no_variable_changes_the_user_options(): void
    {
        $names = [];
        foreach (['MOTHTRAP_', 'RUSTYBAR_'] as $prefix) {
            $names["{$prefix}SEND_USER_IP"] = 'false';
            $names["{$prefix}SEND_USER_EMAIL"] = 'true';
            $names["{$prefix}SEND_USER_NAME"] = 'true';
        }
        $before = $_SERVER;
        $_SERVER = $names + $_SERVER;
        try {
            $config = require __DIR__ . '/../config/mothtrap.php';
            // An old name that has no effect needs no warning.
            $old = OldNames::oldEnvNames();
        } finally {
            $_SERVER = $before;
        }

        self::assertSame([true, false, false], [$config['send_user_ip'], $config['send_user_email'], $config['send_user_name']]);
        self::assertSame([], $old);
    }

    #[DefineEnvironment('hidden')]
    public function test_scrub_fields_keeps_the_address_out(): void
    {
        Mothtrap::setUser(['id' => 7, 'ip_address' => '198.51.100.7']);

        self::assertSame(['id' => '7'], $this->eventOf('/boom')['user']);
    }

    #[DefineEnvironment('forwarded')]
    public function test_the_header_of_the_proxies_goes_out_with_its_name(): void
    {
        self::assertSame('198.51.100.1, 10.0.0.1', $this->eventOf('/boom')['request']['headers']['X-Forwarded-For']);
    }

    public function test_the_trusted_proxies_of_the_app_apply(): void
    {
        $this->app->make(Kernel::class)->pushMiddleware(TrustProxies::class);
        TrustProxies::at([self::ADDRESS, '10.0.0.1']);
        try {
            self::assertSame(['ip_address' => '198.51.100.1'], $this->eventOf('/boom')['user']);
        } finally {
            TrustProxies::flushState();
            Request::setTrustedProxies([], -1);
        }
    }

    public function test_headers_of_the_proxies_that_do_not_agree_lose_only_the_address(): void
    {
        Route::get('/conflict', static function (): never {
            Request::setTrustedProxies([self::ADDRESS], Request::HEADER_FORWARDED | Request::HEADER_X_FORWARDED_FOR);
            throw new RuntimeException('boom');
        });
        try {
            $this->actingAs(new GenericUser(['id' => 42]));
            $event = $this->eventOf('/conflict', ['Forwarded' => 'for=192.0.2.60']);
        } finally {
            Request::setTrustedProxies([], -1);
        }

        self::assertSame(['id' => '42'], $event['user']);
        self::assertSame('GET /conflict', $event['transaction']);
    }

    public function test_a_fallback_page_has_the_address(): void
    {
        Route::fallback(static fn() => throw new RuntimeException('no page'));

        self::assertSame(['ip_address' => self::ADDRESS], $this->eventOf('/missing')['user']);
    }

    public function test_the_address_starts_no_session_and_no_guard(): void
    {
        foreach (['session', 'session.store', 'auth'] as $name) {
            $this->app->resolving($name, static fn() => self::fail("The package started {$name}."));
        }
        $this->app->make(Kernel::class)->handle(Request::create('/warning', server: ['REMOTE_ADDR' => self::ADDRESS]));

        self::assertSame(['ip_address' => self::ADDRESS], $this->onlyEvent()['user']);
    }

    public function test_a_request_with_no_event_does_not_read_the_address(): void
    {
        $request = new class extends Request {
            public static int $reads = 0;

            public function ip(): ?string
            {
                self::$reads++;

                return parent::ip();
            }
        };
        $this->app->make(Kernel::class)->handle($request::create('/ok'));
        self::assertSame(0, $request::$reads);

        $this->app->make(Kernel::class)->handle($request::create('/boom'));
        self::assertSame(1, $request::$reads);
    }

    public function test_work_with_no_request_has_no_address(): void
    {
        ScriptedJob::$scripts['warns'] = static fn() => Log::warning('in the job');
        ScriptedJob::dispatchSync('warns');
        Artisan::command('address:warn', function (): void {
            Log::warning('in the command');
        });
        Artisan::call('address:warn');
        $this->app->make(Schedule::class)->call(static fn() => Log::warning('in the task'))->everyMinute();
        Artisan::call('schedule:run');
        $events = $this->sentEvents();

        self::assertSame(['in the job', 'in the command', 'in the task'], array_map(static fn(array $event): string => $event['message']['formatted'], $events));
        foreach ($events as $event) {
            self::assertArrayNotHasKey('user', $event);
        }
    }

    public function test_a_command_that_makes_a_request_to_the_app_has_no_address(): void
    {
        // The address of this request is the address of the server.
        $this->app->instance('env', 'production');
        $this->app->make(Kernel::class)->handle(Request::create('/boom'));
        $event = $this->onlyEvent();

        self::assertSame('GET /boom', $event['transaction']);
        self::assertArrayNotHasKey('user', $event);
    }

    public function test_the_test_command_says_that_the_address_goes_out(): void
    {
        Artisan::call('mothtrap:test');

        self::assertStringContainsString('User fields: the events have the id and the IP address.', Artisan::output());
    }

    #[DefineEnvironment('off')]
    public function test_the_test_command_does_not_name_the_address_with_the_option_off(): void
    {
        Artisan::call('mothtrap:test');

        self::assertStringContainsString('User fields: the events have the id. To choose', Artisan::output());
    }
}
