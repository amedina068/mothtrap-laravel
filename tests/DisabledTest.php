<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Tests;

use Illuminate\Support\Facades\Log;
use Orchestra\Testbench\TestCase as Orchestra;
use Rustybar\Client;
use Rustybar\Laravel\RustybarServiceProvider;

final class DisabledTest extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [RustybarServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('rustybar.url', null);
        $app['config']->set('rustybar.key', null);
        $app['config']->set('logging.channels.rustybar', ['driver' => 'rustybar']);
    }

    public function test_with_no_url_and_no_key_the_app_works_and_nothing_is_sent(): void
    {
        $client = $this->app->make(Client::class);

        self::assertFalse($client->isEnabled());
        self::assertNull($client->captureMessage('x'));
        Log::channel('rustybar')->error('The channel still works.');
        self::assertSame([], $client->flush());
    }
}
