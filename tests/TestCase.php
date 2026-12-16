<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Tests;

use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as Orchestra;
use Rustybar\Client;
use Rustybar\Laravel\RustybarServiceProvider;
use Rustybar\Laravel\Tests\Support\Schema;
use Rustybar\Transport\MemoryTransport;
use Rustybar\Transport\TransportInterface;

abstract class TestCase extends Orchestra
{
    protected MemoryTransport $transport;

    /**
     * @param  Application  $app
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [RustybarServiceProvider::class];
    }

    /**
     * @param  Application  $app
     * @return array<string, class-string>
     */
    protected function getPackageAliases($app): array
    {
        return ['Rustybar' => \Rustybar\Laravel\Facades\Rustybar::class];
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $this->transport = new MemoryTransport();
        $app->instance(TransportInterface::class, $this->transport);
        $config = $app['config'];
        $config->set('rustybar.url', 'http://rustybar.test');
        $config->set('rustybar.key', 'rbs_0123456789abcdef0123456789abcdef');
        $config->set('rustybar.release', 'shop@1.0.0');
        $config->set('rustybar.environment', 'testing');
        $config->set('logging.default', 'stack');
        $config->set('logging.channels.stack', ['driver' => 'stack', 'channels' => ['rustybar'], 'ignore_exceptions' => false]);
        $config->set('logging.channels.rustybar', ['driver' => 'rustybar', 'level' => 'warning']);
    }

    /**
     * Sets config values for one test. Testbench runs the DefineEnvironment
     * method of a test before defineEnvironment(), so the values go in a
     * booting callback, which runs after both and before the SDK starts.
     *
     * @param  Application  $app
     * @param  array<string, mixed>  $values
     */
    protected function override($app, array $values, bool $realTransport = false): void
    {
        $app->booting(static function () use ($app, $values, $realTransport): void {
            foreach ($values as $key => $value) {
                $app['config']->set($key, $value);
            }
            if ($realTransport) {
                $app->offsetUnset(TransportInterface::class);
            }
        });
    }

    protected function client(): Client
    {
        return $this->app->make(Client::class);
    }

    /**
     * Sends the buffer and returns the events, each one checked against the
     * protocol schema.
     *
     * @return list<array<mixed>>
     */
    protected function sentEvents(): array
    {
        $this->client()->flush();
        foreach ($this->transport->batches as $batch) {
            Schema::assertValidBatch($batch);
        }

        return $this->transport->events();
    }

    /**
     * @return array<mixed>
     */
    protected function onlyEvent(): array
    {
        $events = $this->sentEvents();
        self::assertCount(1, $events);

        return $events[0];
    }
}
