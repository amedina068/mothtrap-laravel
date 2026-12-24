<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Mothtrap\Laravel\Tests\Support\Fpm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A small Laravel app in real processes: PHP-FPM with its default log
 * settings, and the command line. The tests show that the user has the
 * response before the package sends, and that each line of the SDK reaches
 * the log.
 */
final class ProcessTest extends TestCase
{
    private const SCRIPT = __DIR__ . '/Fixtures/app/index.php';

    /** Nothing listens on this port. */
    private const DOWN = 'http://127.0.0.1:1';

    private string $folder;

    private ?Fpm $fpm = null;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/mothtrap-app-' . bin2hex(random_bytes(6));
        mkdir($this->folder, 0o700);
    }

    protected function tearDown(): void
    {
        $this->fpm?->stop();
        foreach ([...glob($this->folder . '/mothtrap-*/*') ?: [], ...glob($this->folder . '/*') ?: []] as $path) {
            is_dir($path) ? rmdir($path) : @unlink($path);
        }
        rmdir($this->folder);
    }

    /**
     * @param  array<string, string>  $params
     * @return array{body: string, log: string}
     */
    private function get(string $path, string $url, array $params = []): array
    {
        if ($this->fpm === null) {
            $binary = Fpm::binary();
            if ($binary === null || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
                self::markTestSkipped('This test needs the PHP-FPM of this PHP version, and a user that is not root.');
            }
            $this->fpm = Fpm::start($binary, $this->folder);
        }

        return $this->fpm->get(self::SCRIPT, '', ['REQUEST_URI' => $path, 'SCRIPT_NAME' => '/index.php', 'SERVER_NAME' => 'localhost', 'HTTP_HOST' => 'localhost', 'MOTHTRAP_URL' => $url] + $params);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pages(): iterable
    {
        yield 'a normal response' => ['/warn'];
        yield 'exit()' => ['/exit'];
        yield 'dd()' => ['/dd'];
        yield 'Artisan::call()' => ['/artisan'];
    }

    #[DataProvider('pages')]
    public function test_the_user_has_the_response_before_the_server_answers(string $page): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $url = 'http://' . stream_socket_get_name($server, false);

        // The server answers only after the page is complete. If the package
        // sent before the end of the response, the page would come after the
        // time limit of the send, and the package would have closed its
        // connection.
        self::assertStringContainsString('page', $this->get($page, $url)['body']);
        $connection = stream_socket_accept($server, 5);
        self::assertIsResource($connection);
        self::assertStringContainsString('POST /api/ingest/v1/batch', (string) fgets($connection));
        $length = 0;
        while (($line = trim((string) fgets($connection))) !== '') {
            $length = sscanf(strtolower($line), 'content-length: %d')[0] ?? $length;
        }
        self::assertSame($length, strlen((string) stream_get_contents($connection, $length)));
        $read = [$connection];
        $none = [];
        self::assertSame(0, stream_select($read, $none, $none, 0), 'The package still waits for the answer.');
        $body = '{"items":[]}';
        fwrite($connection, "HTTP/1.1 202 Accepted\r\nMothtrap-Protocol: 1.3\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
        fclose($connection);

        $next = $this->get('/ok', $url);
        self::assertSame('page', $next['body']);
        self::assertStringNotContainsString('[mothtrap]', $next['log']);
    }

    public function test_the_next_request_writes_the_line_of_an_outage(): void
    {
        self::assertSame(['body' => 'page', 'log' => ''], $this->get('/warn', self::DOWN));
        $log = $this->get('/ok', self::DOWN)['log'];

        self::assertStringContainsString('[mothtrap] Outage pause of 60 seconds for 127.0.0.1', $log);
        self::assertSame(1, substr_count($log, '[mothtrap]'));
        self::assertSame('', $this->get('/ok', self::DOWN)['log']);
    }

    public function test_each_command_writes_what_it_lost(): void
    {
        self::assertStringContainsString('[mothtrap] Outage pause of 60 seconds for 127.0.0.1', $this->command());
        // A new process in the same pause.
        $lines = explode("\n", trim($this->command()));
        self::assertCount(2, $lines);
        self::assertStringStartsWith('[mothtrap] This process drops its events for 127.0.0.1 until ', $lines[0]);
        self::assertSame('[mothtrap] This process ends. It dropped 3 events for 127.0.0.1.', $lines[1]);
    }

    public function test_a_healthy_process_never_calls_the_cache_store_of_the_app(): void
    {
        $calls = ['STORE_CALLS' => $this->folder . '/calls'];
        self::assertSame('', $this->command('app:ok', $calls));
        self::assertSame(['body' => 'page', 'log' => ''], $this->get('/ok', self::DOWN, $calls));
        self::assertFileDoesNotExist($calls['STORE_CALLS']);

        // The test can fail: an event does call the store.
        $this->get('/warn', self::DOWN, $calls);
        self::assertFileExists($calls['STORE_CALLS']);
    }

    public function test_a_command_that_a_person_types_wrong_makes_no_event(): void
    {
        foreach ([['pty'], ['file', '/dev/null', 'r']] as $index => $input) {
            $process = proc_open(
                [PHP_BINARY, '-d', 'error_log=' . $this->folder . '/log', '-d', 'sys_temp_dir=' . $this->folder, self::SCRIPT, 'app:no-such-command'],
                [0 => $input, 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
                null,
                ['MOTHTRAP_URL' => self::DOWN] + getenv(),
            );
            self::assertIsResource($process);
            proc_close($process);
            // An event of a cron job starts the outage pause.
            self::assertSame($index === 1, is_file($this->folder . '/log'));
        }
    }

    /**
     * @param  array<string, string>  $env
     */
    private function command(string $name = 'app:warn', array $env = []): string
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'error_log=', '-d', 'log_errors=1', '-d', 'sys_temp_dir=' . $this->folder, self::SCRIPT, $name],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['MOTHTRAP_URL' => self::DOWN] + $env + getenv(),
        );
        self::assertIsResource($process);
        $log = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $log);

        return $log;
    }
}
