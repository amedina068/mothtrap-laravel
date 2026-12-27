<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Sleep;
use Mothtrap\Laravel\Console\TestException;
use Mothtrap\Laravel\Tests\Support\ReferenceServer;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProviderExternal;

final class TestCommandTest extends TestCase
{
    protected function noUrl($app): void
    {
        $this->override($app, ['mothtrap.url' => null]);
    }

    protected function referenceServer($app): void
    {
        ReferenceServer::url();
        ReferenceServer::reset();
        $this->override($app, ['mothtrap.url' => ReferenceServer::url(), 'mothtrap.key' => ReferenceServer::SERVER_KEY], true);
    }

    protected function disabledKey($app): void
    {
        ReferenceServer::url();
        ReferenceServer::reset();
        $this->override($app, ['mothtrap.url' => ReferenceServer::url(), 'mothtrap.key' => ReferenceServer::DISABLED_SERVER_KEY], true);
    }

    public function test_it_sends_a_test_exception_and_a_test_message(): void
    {
        $this->artisan('mothtrap:test')
            ->expectsOutputToContain('The server answered 202 in ')
            ->doesntExpectOutputToContain('The server is slow.')
            ->expectsOutputToContain('The server accepted 2 of 2 items.')
            ->expectsOutputToContain('Exception event id: ')
            ->assertExitCode(0);

        $events = $this->transport->events();
        self::assertSame(TestException::class, $events[0]['exceptions'][0]['type']);
        self::assertSame('This is a test message from php artisan mothtrap:test.', $events[1]['message']['formatted']);
    }

    #[DefineEnvironment('noUrl')]
    public function test_it_fails_with_no_url(): void
    {
        $this->artisan('mothtrap:test')
            ->expectsOutputToContain('MOTHTRAP_URL or MOTHTRAP_KEY is empty')
            ->assertExitCode(1);
    }

    #[DefineEnvironment('referenceServer')]
    public function test_it_reaches_the_reference_server(): void
    {
        $this->artisan('mothtrap:test')
            ->expectsOutputToContain('The server accepted 2 of 2 items.')
            ->expectsOutputToContain('/projects/1/issues?query=TestException')
            ->assertExitCode(0);

        self::assertCount(2, ReferenceServer::events());
    }

    #[DefineEnvironment('disabledKey')]
    public function test_a_refused_key_prints_the_code_and_the_fix(): void
    {
        $this->artisan('mothtrap:test')
            ->expectsOutputToContain('The server refused the test with 403 key_disabled.')
            ->expectsOutputToContain('Turn the key on in the Keys page, or use another key.')
            ->assertExitCode(1);
    }

    /**
     * The server knows a new key only after some seconds.
     */
    #[DefineEnvironment('referenceServer')]
    public function test_a_new_key_gets_more_attempts(): void
    {
        Sleep::fake();
        ReferenceServer::faults(array_fill(0, 3, ['status' => 403, 'code' => 'invalid_key']));

        $this->artisan('mothtrap:test')
            ->expectsOutput('The server does not know the key. A new key can need 5 seconds, so the command tries again for 8 seconds.')
            ->expectsOutputToContain('The server accepted 2 of 2 items.')
            ->doesntExpectOutputToContain('The server refused the test')
            ->assertExitCode(0);

        Sleep::assertSleptTimes(3);
        self::assertCount(2, ReferenceServer::events());
    }

    #[DefineEnvironment('referenceServer')]
    public function test_a_wrong_key_fails_after_the_last_attempt(): void
    {
        Sleep::fake();
        ReferenceServer::faults(array_fill(0, 20, ['status' => 403, 'code' => 'invalid_key']));

        self::assertSame(1, Artisan::call('mothtrap:test'));
        $output = Artisan::output();

        self::assertSame(1, substr_count($output, 'The server does not know the key.'));
        self::assertSame(1, substr_count($output, 'The server refused the test with 403 invalid_key.'));
        self::assertStringContainsString('Copy the current server key from the Keys page of the project.', $output);
        Sleep::assertSleptTimes(8);
    }

    #[DefineEnvironment('disabledKey')]
    public function test_another_refusal_gets_no_more_attempts(): void
    {
        Sleep::fake();
        $this->artisan('mothtrap:test')->assertExitCode(1);

        Sleep::assertNeverSlept();
    }

    #[DefineEnvironment('referenceServer')]
    public function test_it_ignores_the_outage_pause_of_the_app(): void
    {
        $this->client()->state()->startPause();
        self::assertTrue($this->client()->state()->isPaused());

        $this->artisan('mothtrap:test')->assertExitCode(0);

        self::assertCount(2, ReferenceServer::events());
    }

    #[DefineEnvironment('referenceServer')]
    public function test_it_warns_when_the_answer_needs_more_than_one_second(): void
    {
        ReferenceServer::faults([['delayMs' => 1200]]);

        $this->artisan('mothtrap:test')
            ->expectsOutputToContain('The server answered 202 in 1.')
            ->expectsOutputToContain('The server is slow. When a send needs more than 1 second')
            ->assertExitCode(0);
    }

    protected function noServer($app): void
    {
        $this->override($app, ['mothtrap.url' => 'http://127.0.0.1:1'], true);
    }

    #[DefineEnvironment('noServer')]
    public function test_no_answer_prints_the_time_and_what_the_app_does(): void
    {
        $this->artisan('mothtrap:test')
            ->expectsOutputToContain('The server gave no answer in ')
            ->expectsOutputToContain('The app keeps working. It drops its events until the server answers again.')
            ->assertExitCode(1);
        self::assertFalse($this->client()->state()->isPaused(), 'The test of a person does not pause the app.');
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  list<string>  $lines
     */
    #[DefineEnvironment('referenceServer')]
    #[DataProviderExternal(ReferenceServer::class, 'foreignAnswers')]
    public function test_an_answer_that_is_not_from_mothtrap_prints_its_cause_and_the_fix(array $answer, array $lines): void
    {
        ReferenceServer::faults([$answer]);

        $command = $this->artisan('mothtrap:test')
            ->expectsOutput('Mothtrap did not get the test.')
            ->doesntExpectOutputToContain('The server refused the test');
        foreach ($lines as $line) {
            $command->expectsOutputToContain($line);
        }
        $command->assertExitCode(1);
    }

    #[DefineEnvironment('referenceServer')]
    public function test_it_tells_that_the_app_is_in_a_pause_and_does_not_end_the_pause(): void
    {
        $state = $this->client()->state();
        $state->startPause(0.0, 'the server answered 503');
        $end = gmdate('Y-m-d H:i:', (int) ceil($state->waitFor('event')['until']));

        $this->artisan('mothtrap:test')
            ->expectsOutputToContain('The server accepted 2 of 2 items.')
            ->expectsOutputToContain('The app sends nothing until ' . $end)
            ->expectsOutput('Cause: outage pause, the server answered 503. This test does not end the wait.')
            ->expectsOutputToContain('This command sees only the send state of its own user.')
            ->assertExitCode(0);

        self::assertTrue($state->isPaused());
    }

    #[DefineEnvironment('referenceServer')]
    public function test_it_tells_that_a_refused_key_turned_off_the_app(): void
    {
        $this->client()->state()->disable('invalid_key');

        $this->artisan('mothtrap:test')
            ->expectsOutput('Cause: refusal, the server answered invalid_key. This test does not end the wait.')
            ->assertExitCode(0);
    }

    public function test_it_gives_no_warning_when_the_app_can_send(): void
    {
        $this->artisan('mothtrap:test')->doesntExpectOutputToContain('The app sends nothing until')->assertExitCode(0);
    }
}
