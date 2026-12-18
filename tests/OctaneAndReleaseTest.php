<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Mothtrap\Client;
use Orchestra\Testbench\Attributes\DefineEnvironment;

final class OctaneAndReleaseTest extends TestCase
{
    protected function releaseFromConfigFile($app): void
    {
        // Load the package config file again, as a fresh app does.
        putenv('MOTHTRAP_RELEASE=from-env@1.2.3');
        $_ENV['MOTHTRAP_RELEASE'] = $_SERVER['MOTHTRAP_RELEASE'] = 'from-env@1.2.3';
        $release = (require __DIR__ . '/../config/mothtrap.php')['release'];
        putenv('MOTHTRAP_RELEASE');
        unset($_ENV['MOTHTRAP_RELEASE'], $_SERVER['MOTHTRAP_RELEASE']);
        $this->override($app, ['mothtrap.release' => $release]);
    }

    public function test_an_octane_request_starts_with_a_clean_scope(): void
    {
        $client = $this->client();
        $client->getScope()->setTag('leftover', 'yes');
        $client->addBreadcrumb('from the last request');
        $this->app['events']->dispatch('Laravel\Octane\Events\RequestReceived');
        $client->captureMessage('next request');
        $event = $this->onlyEvent();

        self::assertArrayNotHasKey('tags', $event);
        self::assertArrayNotHasKey('breadcrumbs', $event);
    }

    #[DefineEnvironment('releaseFromConfigFile')]
    public function test_the_release_comes_from_the_environment(): void
    {
        self::assertSame('from-env@1.2.3', $this->app->make(Client::class)->options->release);
    }
}
