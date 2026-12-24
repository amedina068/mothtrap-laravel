<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Support\Facades\Log;
use Mothtrap\Client;
use Mothtrap\Laravel\MothtrapServiceProvider;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\TestCase as Orchestra;

final class DisabledTest extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [MothtrapServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('mothtrap.url', null);
        $app['config']->set('mothtrap.key', null);
        $app['config']->set('logging.channels.mothtrap', ['driver' => 'mothtrap']);
    }

    private static int $releases = 0;

    protected function turnedOff($app): void
    {
        $app->booting(static function () use ($app): void {
            $app['config']->set('mothtrap', array_replace($app['config']->get('mothtrap'), [
                'url' => 'http://mothtrap.test',
                'key' => 'mts_0123456789abcdef0123456789abcdef',
                'enabled' => false,
                'release' => static function (): string {
                    self::$releases++;

                    return 'shop@1.0.0';
                },
            ]));
        });
    }

    #[DefineEnvironment('turnedOff')]
    public function test_an_sdk_that_is_off_listens_to_nothing_and_runs_no_code_of_the_app(): void
    {
        $client = $this->app->make(Client::class);
        self::assertFalse($client->isEnabled());
        self::assertSame(0, self::$releases);

        foreach ((new \ReflectionProperty($this->app['events'], 'listeners'))->getValue($this->app['events']) as $event => $listeners) {
            foreach ($listeners as $listener) {
                if ($listener instanceof \Closure) {
                    self::assertStringNotContainsString('Mothtrap', (string) (new \ReflectionFunction($listener))->getFileName(), $event);
                    self::assertStringNotContainsString('/src/Integrations/', (string) (new \ReflectionFunction($listener))->getFileName(), $event);
                }
            }
        }
        $handler = $this->app->make(\Illuminate\Foundation\Exceptions\Handler::class);
        self::assertSame([], (new \ReflectionProperty(\Illuminate\Foundation\Exceptions\Handler::class, 'reportCallbacks'))->getValue($handler));
        $client->addBreadcrumb('a step', data: ['x' => 1]);
        self::assertSame([], $client->getScope()->getBreadcrumbs());
    }

    public function test_with_no_url_and_no_key_the_app_works_and_nothing_is_sent(): void
    {
        $client = $this->app->make(Client::class);

        self::assertFalse($client->isEnabled());
        self::assertNull($client->captureMessage('x'));
        Log::channel('mothtrap')->error('The channel still works.');
        self::assertSame([], $client->flush());
    }
}
