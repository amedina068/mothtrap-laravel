<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Mothtrap\Client;
use Mothtrap\Laravel\OldNames;
use Mothtrap\SdkLogger;
use Mothtrap\Transport\MemoryTransport;
use Mothtrap\Transport\TransportInterface;

/**
 * The fallbacks for the names of rustybar-laravel 0.1: the old config file
 * config/rustybar.php and the old env names RUSTYBAR_*.
 */
final class OldNamesTest extends TestCase
{
    private const OLD_ENV = [
        'RUSTYBAR_URL' => 'https://old.example.com',
        'RUSTYBAR_KEY' => 'rbs_0123456789abcdef0123456789abcdef',
        'RUSTYBAR_RELEASE' => 'shop@0.9.0',
    ];

    /** @var list<string> */
    private array $logged = [];

    /** @var array<string, string|false> The values of phpunit.xml.dist. */
    private array $saved = [];

    protected function tearDown(): void
    {
        foreach (array_keys(self::OLD_ENV) as $name) {
            self::setEnv($name, null);
        }
        foreach ($this->saved as $name => $value) {
            self::setEnv($name, $value === false ? null : $value);
        }
        parent::tearDown();
    }

    /**
     * phpunit.xml.dist sets MOTHTRAP_URL and MOTHTRAP_KEY to an empty value.
     * A set name wins over the old name, so the env tests remove them.
     */
    private function withoutNewEnvNames(): void
    {
        foreach (['MOTHTRAP_URL', 'MOTHTRAP_KEY'] as $name) {
            $this->saved[$name] = getenv($name);
            self::setEnv($name, null);
        }
    }

    private static function setEnv(string $name, ?string $value): void
    {
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);

            return;
        }
        putenv($name . '=' . $value);
        $_ENV[$name] = $_SERVER[$name] = $value;
    }

    private function logger(): SdkLogger
    {
        return new SdkLogger(function (string $message): void {
            $this->logged[] = $message;
        });
    }

    /**
     * An app with the old published file config/rustybar.php and no
     * config/mothtrap.php. Laravel loads the config files before it
     * registers the providers, so the test sets the old config at that time.
     *
     * @param  Application  $app
     */
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);
        if ($this->name() !== 'test_the_sdk_reads_the_old_config_file_when_the_new_one_is_missing') {
            return;
        }
        foreach (self::OLD_ENV as $name => $value) {
            self::setEnv($name, $value);
        }
        $app['config']->set('rustybar', require __DIR__ . '/Fixtures/rustybar-config-0.1.php');
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        if ($this->name() !== 'test_the_sdk_reads_the_old_config_file_when_the_new_one_is_missing') {
            parent::defineEnvironment($app);

            return;
        }
        $this->transport = new MemoryTransport();
        $app->instance(TransportInterface::class, $this->transport);
    }

    public function test_the_sdk_reads_the_old_config_file_when_the_new_one_is_missing(): void
    {
        $options = $this->app->make(Client::class)->options;

        self::assertSame('https://old.example.com', $options->url);
        self::assertSame('rbs_0123456789abcdef0123456789abcdef', $options->key);
        self::assertSame('shop@0.9.0', $options->release);
        self::assertTrue($this->app->make(Client::class)->isEnabled());
        // The defaults of config/mothtrap.php fill the keys that the old file does not have.
        self::assertSame('never', $this->app['config']->get('mothtrap.request_body'));
    }

    public function test_the_old_config_file_logs_one_warning(): void
    {
        $config = new Repository(['rustybar' => ['url' => 'https://old.example.com']]);
        OldNames::apply($config, $this->logger());

        self::assertSame('https://old.example.com', $config->get('mothtrap.url'));
        self::assertCount(1, $this->logged);
        self::assertStringContainsString('config/rustybar.php is deprecated', $this->logged[0]);
    }

    public function test_the_new_config_file_wins_over_the_old_one(): void
    {
        $config = new Repository([
            'rustybar' => ['url' => 'https://old.example.com'],
            'mothtrap' => ['url' => 'https://new.example.com'],
        ]);
        OldNames::apply($config, $this->logger());

        self::assertSame('https://new.example.com', $config->get('mothtrap.url'));
        self::assertCount(1, $this->logged);
    }

    public function test_no_old_name_logs_nothing(): void
    {
        OldNames::apply(new Repository(['mothtrap' => ['url' => 'https://new.example.com']]), $this->logger());

        self::assertSame([], $this->logged);
    }

    public function test_the_old_config_file_loads_with_its_release_closure(): void
    {
        self::assertSame(\Mothtrap\Release::fromGit(base_path()), \Rustybar\Release::fromGit(base_path()));
        $config = require __DIR__ . '/Fixtures/rustybar-config-0.1.php';

        self::assertArrayHasKey('release', $config);
    }

    public function test_the_config_file_reads_an_old_env_name_when_the_new_one_is_not_set(): void
    {
        $this->withoutNewEnvNames();
        self::setEnv('RUSTYBAR_URL', 'https://old.example.com');
        $config = require __DIR__ . '/../config/mothtrap.php';

        self::assertSame('https://old.example.com', $config['url']);
        self::assertSame(['RUSTYBAR_URL'], OldNames::oldEnvNames());
    }

    public function test_an_old_env_name_logs_one_warning_with_the_new_name(): void
    {
        $this->withoutNewEnvNames();
        self::setEnv('RUSTYBAR_URL', 'https://old.example.com');
        self::setEnv('RUSTYBAR_KEY', 'rbs_0123456789abcdef0123456789abcdef');
        OldNames::apply(new Repository([]), $this->logger());

        self::assertSame(['[mothtrap] The env names RUSTYBAR_URL, RUSTYBAR_KEY are deprecated. Rename them to MOTHTRAP_URL, MOTHTRAP_KEY. Version 1.0.0 stops reading the old names.'], $this->logged);
    }

    public function test_a_new_env_name_wins_over_an_old_one(): void
    {
        $this->withoutNewEnvNames();
        self::setEnv('MOTHTRAP_URL', 'https://new.example.com');
        self::setEnv('RUSTYBAR_URL', 'https://old.example.com');
        $config = require __DIR__ . '/../config/mothtrap.php';

        self::assertSame('https://new.example.com', $config['url']);
        self::assertSame([], OldNames::oldEnvNames());
    }
}
