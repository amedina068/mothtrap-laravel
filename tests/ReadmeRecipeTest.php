<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Route;
use Mothtrap\Laravel\Facades\Mothtrap;
use Mothtrap\Laravel\MothtrapServiceProvider;
use Mothtrap\Laravel\Tests\Fixtures\MemoryTransportProvider;
use Mothtrap\Transport\TransportInterface;
use Orchestra\Testbench\TestCase;
use RuntimeException;

/**
 * The examples of the README sections "Identify the user", "Tests of your app"
 * and "Choose what to report", in an app with no URL and no key.
 */
final class ReadmeRecipeTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [MothtrapServiceProvider::class, MemoryTransportProvider::class];
    }

    public function test_an_app_reads_its_events_in_a_test(): void
    {
        Route::get('/broken', static fn() => throw new RuntimeException('broken'));

        $this->get('/broken')->assertStatus(500);

        Mothtrap::flush();
        $events = $this->app->make(TransportInterface::class)->events();
        self::assertSame('RuntimeException', $events[0]['exceptions'][0]['type']);
    }

    public function test_the_example_of_the_log_channel_chooses_the_user_fields(): void
    {
        self::assertSame(1, preg_match("/^```php\n('mothtrap' => \\[\n(?:    .*\n)*    'user' => .*\n\\],)\n```/m", (string) file_get_contents(dirname(__DIR__) . '/README.md'), $match));
        config(['logging.channels' => eval('return [' . $match[1] . '];')]);
        auth()->setUser(new GenericUser(['id' => 42, 'username' => 'ana1', 'email' => 'ana@example.com']));

        self::assertSame(['id' => '42', 'username' => 'ana1'], Mothtrap::currentUser());
    }

    /**
     * PHP reads the example from its own file, as an app does.
     */
    public function test_the_example_of_before_send_loses_no_exception(): void
    {
        self::assertSame(1, preg_match('/^```php\n((?:(?!^```).)*final class OnlyPaidPlans.*?)^```/ms', (string) file_get_contents(dirname(__DIR__) . '/README.md'), $match));
        self::assertSame(1, preg_match("/^'before_send' => (App\\\\[\\w\\\\]+)::class,$/m", (string) file_get_contents(dirname(__DIR__) . '/README.md'), $name));
        $file = (string) tempnam(sys_get_temp_dir(), 'mothtrap');
        file_put_contents($file, "<?php\n" . $match[1]);
        try {
            require $file;
        } finally {
            unlink($file);
        }
        $beforeSend = $this->app->make($name[1]);

        self::assertIsCallable($beforeSend);
        self::assertSame(['message' => 'x'], $beforeSend(['message' => 'x'], new RuntimeException('broken')));
        self::assertNull($beforeSend(['tags' => ['plan' => 'free']], null));
    }
}
