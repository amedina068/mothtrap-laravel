<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Support\Facades\Log;
use Mothtrap\Client;
use Mothtrap\Laravel\MothtrapServiceProvider;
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

    public function test_with_no_url_and_no_key_the_app_works_and_nothing_is_sent(): void
    {
        $client = $this->app->make(Client::class);

        self::assertFalse($client->isEnabled());
        self::assertNull($client->captureMessage('x'));
        Log::channel('mothtrap')->error('The channel still works.');
        self::assertSame([], $client->flush());
    }
}
