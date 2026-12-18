<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Foundation\Application;
use Mothtrap\Client;
use Mothtrap\Laravel\MothtrapServiceProvider;
use Mothtrap\Laravel\Tests\Support\Schema;
use Mothtrap\Transport\MemoryTransport;
use Mothtrap\Transport\TransportInterface;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected MemoryTransport $transport;

    /**
     * @param  Application  $app
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [MothtrapServiceProvider::class];
    }

    /**
     * @param  Application  $app
     * @return array<string, class-string>
     */
    protected function getPackageAliases($app): array
    {
        return ['Mothtrap' => \Mothtrap\Laravel\Facades\Mothtrap::class];
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $this->transport = new MemoryTransport();
        $app->instance(TransportInterface::class, $this->transport);
        $config = $app['config'];
        $config->set('mothtrap.url', 'http://mothtrap.test');
        $config->set('mothtrap.key', 'mts_0123456789abcdef0123456789abcdef');
        $config->set('mothtrap.release', 'shop@1.0.0');
        $config->set('mothtrap.environment', 'testing');
        $config->set('logging.default', 'stack');
        $config->set('logging.channels.stack', ['driver' => 'stack', 'channels' => ['mothtrap'], 'ignore_exceptions' => false]);
        $config->set('logging.channels.mothtrap', ['driver' => 'mothtrap', 'level' => 'warning']);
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
