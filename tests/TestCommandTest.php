<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Tests;

use Orchestra\Testbench\Attributes\DefineEnvironment;
use Rustybar\Laravel\Console\TestException;
use Rustybar\Laravel\Tests\Support\ReferenceServer;

final class TestCommandTest extends TestCase
{
    protected function noUrl($app): void
    {
        $this->override($app, ['rustybar.url' => null]);
    }

    protected function referenceServer($app): void
    {
        ReferenceServer::url();
        ReferenceServer::reset();
        $this->override($app, ['rustybar.url' => ReferenceServer::url(), 'rustybar.key' => ReferenceServer::SERVER_KEY], true);
    }

    protected function disabledKey($app): void
    {
        ReferenceServer::url();
        ReferenceServer::reset();
        $this->override($app, ['rustybar.url' => ReferenceServer::url(), 'rustybar.key' => ReferenceServer::DISABLED_SERVER_KEY], true);
    }

    public function test_it_sends_a_test_exception_and_a_test_message(): void
    {
        $this->artisan('rustybar:test')
            ->expectsOutputToContain('The server answered 202.')
            ->expectsOutputToContain('The server accepted 2 of 2 items.')
            ->expectsOutputToContain('Exception event id: ')
            ->assertExitCode(0);

        $events = $this->transport->events();
        self::assertSame(TestException::class, $events[0]['exceptions'][0]['type']);
        self::assertSame('This is a test message from php artisan rustybar:test.', $events[1]['message']['formatted']);
    }

    #[DefineEnvironment('noUrl')]
    public function test_it_fails_with_no_url(): void
    {
        $this->artisan('rustybar:test')
            ->expectsOutputToContain('RUSTYBAR_URL or RUSTYBAR_KEY is empty')
            ->assertExitCode(1);
    }

    #[DefineEnvironment('referenceServer')]
    public function test_it_reaches_the_reference_server(): void
    {
        $this->artisan('rustybar:test')
            ->expectsOutputToContain('The server accepted 2 of 2 items.')
            ->expectsOutputToContain('/projects/1/issues?query=TestException')
            ->assertExitCode(0);

        self::assertCount(2, ReferenceServer::events());
    }

    #[DefineEnvironment('disabledKey')]
    public function test_a_refused_key_prints_the_code_and_the_fix(): void
    {
        $this->artisan('rustybar:test')
            ->expectsOutputToContain('The server refused the test with 403 key_disabled.')
            ->expectsOutputToContain('Turn the key on in the Keys page, or use another key.')
            ->assertExitCode(1);
    }
}
