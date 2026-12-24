<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Support\ServiceProvider;
use Mothtrap\Client;
use Mothtrap\Laravel\ClientFactory;
use Mothtrap\Laravel\Facades\Mothtrap;
use Mothtrap\Laravel\MothtrapManager;
use Mothtrap\Laravel\MothtrapServiceProvider;
use Mothtrap\Mothtrap as GlobalMothtrap;
use Orchestra\Testbench\Attributes\DefineEnvironment;

final class ServiceProviderTest extends TestCase
{
    public function test_composer_json_declares_the_provider_and_the_facade_for_auto_discovery(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true);

        self::assertSame([MothtrapServiceProvider::class], $composer['extra']['laravel']['providers']);
        self::assertSame(['Mothtrap' => Mothtrap::class], $composer['extra']['laravel']['aliases']);
    }

    public function test_the_config_has_the_defaults(): void
    {
        $config = $this->app['config']->get('mothtrap');

        self::assertSame('never', $config['request_body']);
        self::assertFalse($config['send_user_email']);
        self::assertFalse($config['breadcrumbs']['queries']);
        self::assertFalse($config['breadcrumbs']['query_bindings']);
        self::assertTrue($config['breadcrumbs']['logs']);
    }

    public function test_the_config_can_be_published(): void
    {
        self::assertArrayHasKey(
            realpath(__DIR__ . '/../config/mothtrap.php'),
            array_flip(array_map('realpath', array_keys(ServiceProvider::pathsToPublish(MothtrapServiceProvider::class, 'mothtrap-config')))),
        );
    }

    public function test_the_client_is_one_singleton_and_the_global_client(): void
    {
        $client = $this->app->make(Client::class);

        self::assertSame($client, $this->app->make(Client::class));
        self::assertSame($client, $this->app->make(MothtrapManager::class)->client());
        self::assertSame($client, GlobalMothtrap::getClient());
        self::assertTrue($client->isEnabled());
        self::assertSame('shop@1.0.0', $client->options->release);
        self::assertSame('testing', $client->options->environment);
        self::assertSame($this->app->basePath(), $client->options->projectRoot);
        self::assertFalse($client->options->registerErrorHandlers);
    }

    protected function sendOptions($app): void
    {
        $this->override($app, [
            'mothtrap.mode' => 'worker',
            'mothtrap.timeout' => 1.5,
            'mothtrap.connect_timeout' => 0.5,
            'mothtrap.outage_pause' => 90,
            'mothtrap.max_buffer_items' => 20,
            'mothtrap.max_buffer_bytes' => 4096,
        ]);
    }

    #[DefineEnvironment('sendOptions')]
    public function test_the_client_gets_the_send_options_of_the_config(): void
    {
        $options = $this->client()->options;

        self::assertSame(
            ['worker', 1.5, 0.5, 90.0, 20, 4096],
            [$options->mode, $options->timeout, $options->connectTimeout, $options->outagePause, $options->maxBufferItems, $options->maxBufferBytes],
        );
    }

    public function test_the_facade_sends_an_event_with_the_laravel_sdk_name(): void
    {
        $id = Mothtrap::captureMessage('From the facade');
        $this->client()->flush();
        $batch = $this->transport->batches[0];

        self::assertSame($id, $batch['items'][0]['id']);
        self::assertSame('mothtrap.php.laravel', $batch['sdk']['name']);
        self::assertContains('exception_handler', $batch['sdk']['integrations']);
        self::assertContains('queue', $batch['sdk']['integrations']);
        self::assertContains(['name' => 'composer:mothtrap/mothtrap-laravel', 'version' => ClientFactory::VERSION], $batch['sdk']['packages']);
        self::assertSame('laravel', $batch['items'][0]['data']['contexts']['framework']['name']);
    }
}
