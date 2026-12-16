<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Tests;

use Illuminate\Support\ServiceProvider;
use Rustybar\Client;
use Rustybar\Laravel\Facades\Rustybar;
use Rustybar\Laravel\RustybarManager;
use Rustybar\Laravel\RustybarServiceProvider;
use Rustybar\Rustybar as GlobalRustybar;

final class ServiceProviderTest extends TestCase
{
    public function test_composer_json_declares_the_provider_and_the_facade_for_auto_discovery(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true);

        self::assertSame([RustybarServiceProvider::class], $composer['extra']['laravel']['providers']);
        self::assertSame(['Rustybar' => Rustybar::class], $composer['extra']['laravel']['aliases']);
    }

    public function test_the_config_has_the_defaults(): void
    {
        $config = $this->app['config']->get('rustybar');

        self::assertSame('never', $config['request_body']);
        self::assertFalse($config['send_user_email']);
        self::assertFalse($config['breadcrumbs']['queries']);
        self::assertFalse($config['breadcrumbs']['query_bindings']);
        self::assertTrue($config['breadcrumbs']['logs']);
    }

    public function test_the_config_can_be_published(): void
    {
        self::assertArrayHasKey(
            realpath(__DIR__ . '/../config/rustybar.php'),
            array_flip(array_map('realpath', array_keys(ServiceProvider::pathsToPublish(RustybarServiceProvider::class, 'rustybar-config')))),
        );
    }

    public function test_the_client_is_one_singleton_and_the_global_client(): void
    {
        $client = $this->app->make(Client::class);

        self::assertSame($client, $this->app->make(Client::class));
        self::assertSame($client, $this->app->make(RustybarManager::class)->client());
        self::assertSame($client, GlobalRustybar::getClient());
        self::assertTrue($client->isEnabled());
        self::assertSame('shop@1.0.0', $client->options->release);
        self::assertSame('testing', $client->options->environment);
        self::assertSame($this->app->basePath(), $client->options->projectRoot);
        self::assertFalse($client->options->registerErrorHandlers);
    }

    public function test_the_facade_sends_an_event_with_the_laravel_sdk_name(): void
    {
        $id = Rustybar::captureMessage('From the facade');
        $this->client()->flush();
        $batch = $this->transport->batches[0];

        self::assertSame($id, $batch['items'][0]['id']);
        self::assertSame('rustybar.php.laravel', $batch['sdk']['name']);
        self::assertContains('exception_handler', $batch['sdk']['integrations']);
        self::assertContains('queue', $batch['sdk']['integrations']);
        self::assertContains(['name' => 'composer:rustybar/rustybar-laravel', 'version' => '0.1.0'], $batch['sdk']['packages']);
        self::assertSame('laravel', $batch['items'][0]['data']['contexts']['framework']['name']);
    }
}
