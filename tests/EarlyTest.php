<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Mothtrap\Laravel\Tests\Support\ReferenceServer;
use PHPUnit\Framework\TestCase;

/**
 * An exception or a log line in register() of a provider, in a real process.
 */
final class EarlyTest extends TestCase
{
    /**
     * @param  array<string, string>  $env
     * @return array{list<array<mixed>>, string, int}
     */
    private function runApp(string $case, array $env = []): array
    {
        $url = ReferenceServer::url();
        ReferenceServer::reset();
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'error_log=', __DIR__ . '/Fixtures/app/early.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['EARLY' => $case, 'MOTHTRAP_URL' => $url, 'MOTHTRAP_KEY' => ReferenceServer::SERVER_KEY] + $env + getenv(),
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $code = proc_close($process);

        return [array_column(ReferenceServer::events(), 'data'), $output, $code];
    }

    public function test_an_app_with_no_early_event_makes_the_client_at_boot(): void
    {
        [$events, $output, $code] = $this->runApp('nothing');

        self::assertSame([], $events);
        self::assertSame([0, "no client before boot\nthe app runs\n"], [$code, $output]);
    }

    public function test_a_log_line_in_register_arrives_and_the_client_waits_for_the_config(): void
    {
        [$events, $output, $code] = $this->runApp('log', ['MOTHTRAP_ATTACH_STACKTRACE' => 'true']);

        self::assertSame(0, $code, $output);
        self::assertStringContainsString("no client before boot\nthe app runs\n", $output);
        self::assertStringContainsString('early line', strstr($output, 'no client', true) ?: '');
        self::assertCount(1, $events, $output);
        self::assertSame('early line', $events[0]['message']['formatted']);
        self::assertSame('late@1.0.0', $events[0]['release']);
        // The stack is the one of boot(), so it does not go out.
        self::assertArrayNotHasKey('stacktrace', $events[0]);
    }

    public function test_an_exception_in_register_arrives_with_no_values_of_the_query(): void
    {
        [$events, $output] = $this->runApp('throw');

        self::assertStringNotContainsString('the app runs', $output);
        self::assertCount(1, $events, $output);
        self::assertSame('early exception', $events[0]['exceptions'][0]['message']);
        self::assertSame(['type' => 'laravel.exception_handler', 'handled' => false], array_intersect_key($events[0]['exceptions'][0]['mechanism'], ['type' => 1, 'handled' => 1]));
        self::assertStringNotContainsString('secret-value', (string) json_encode($events));
    }

    public function test_an_exception_that_register_logs_and_throws_makes_one_event(): void
    {
        [$events, $output] = $this->runApp('log and report');

        self::assertCount(1, $events, $output);
        self::assertSame('laravel.log', $events[0]['exceptions'][0]['mechanism']['type']);
    }

    public function test_a_fatal_error_in_register_arrives(): void
    {
        [$events, $output] = $this->runApp('fatal');

        self::assertCount(1, $events, $output);
        self::assertStringContainsString('twice', $events[0]['exceptions'][0]['message']);
        self::assertSame('php.shutdown', $events[0]['exceptions'][0]['mechanism']['type']);
        if (PHP_VERSION_ID >= 80500) {
            self::assertContains(Fixtures\EarlyProvider::class . '::register', array_column($events[0]['exceptions'][0]['frames'], 'function'));
        }
    }

    public function test_an_sdk_that_is_off_changes_nothing(): void
    {
        [$events, $output] = $this->runApp('throw', ['MOTHTRAP_ENABLED' => 'false']);

        self::assertSame([], $events);
        self::assertStringContainsString('early exception', $output);
        self::assertStringNotContainsString('[mothtrap]', $output);
    }
}
