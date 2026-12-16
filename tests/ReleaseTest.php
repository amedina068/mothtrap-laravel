<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Tests;

use Orchestra\Testbench\Attributes\DefineEnvironment;
use Rustybar\Client;

final class ReleaseTest extends TestCase
{
    protected function releaseFromConfigFile($app): void
    {
        // Load the package config file again, as a fresh app does.
        putenv('RUSTYBAR_RELEASE=from-env@1.2.3');
        $_ENV['RUSTYBAR_RELEASE'] = $_SERVER['RUSTYBAR_RELEASE'] = 'from-env@1.2.3';
        $release = (require __DIR__ . '/../config/rustybar.php')['release'];
        putenv('RUSTYBAR_RELEASE');
        unset($_ENV['RUSTYBAR_RELEASE'], $_SERVER['RUSTYBAR_RELEASE']);
        $this->override($app, ['rustybar.release' => $release]);
    }

    #[DefineEnvironment('releaseFromConfigFile')]
    public function test_the_release_comes_from_the_environment(): void
    {
        self::assertSame('from-env@1.2.3', $this->app->make(Client::class)->options->release);
    }
}
