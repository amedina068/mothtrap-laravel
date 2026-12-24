<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Mothtrap\Client;
use Mothtrap\Laravel\ClientFactory;
use Mothtrap\Laravel\MothtrapManager;
use Mothtrap\Laravel\MothtrapServiceProvider;
use Mothtrap\Laravel\Tests\Support\Schema;
use Mothtrap\Options;
use Mothtrap\Transport\FileStateStore;
use Mothtrap\Transport\MemoryTransport;
use Mothtrap\Transport\TransportInterface;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected MemoryTransport $transport;

    /** The send state of a test with a real transport. */
    private ?string $stateFolder = null;

    protected function tearDown(): void
    {
        parent::tearDown();
        if ($this->stateFolder !== null) {
            (new Filesystem())->deleteDirectory($this->stateFolder);
            $this->stateFolder = null;
        }
    }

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
     * A test with a real transport keeps the default state files in its own
     * folder. So it finds no pause of another test, of another run or of an
     * app on this computer.
     *
     * @param  Application  $app
     * @param  array<string, mixed>  $values
     */
    protected function override($app, array $values, bool $realTransport = false): void
    {
        $folder = null;
        if ($realTransport) {
            $this->stateFolder = $folder = sys_get_temp_dir() . '/mothtrap-test-' . bin2hex(random_bytes(6));
            mkdir($folder, 0o700);
        }
        $app->booting(static function () use ($app, $values, $folder): void {
            foreach ($values as $key => $value) {
                $app['config']->set($key, $value);
            }
            if ($folder !== null) {
                $app->offsetUnset(TransportInterface::class);
                $app->singleton(MothtrapManager::class, static function () use ($app, $folder): MothtrapManager {
                    $options = ClientFactory::options($app, $app['config']->get('mothtrap'));
                    $options['state_store'] ??= new FileStateStore($folder);

                    return new MothtrapManager(new Client(new Options($options)));
                });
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
