<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Console;

use Illuminate\Console\Command;
use Mothtrap\Client;
use Mothtrap\Laravel\ClientFactory;
use Mothtrap\Level;
use Mothtrap\Options;
use Mothtrap\Transport\HttpTransport;
use Mothtrap\Transport\MemoryStateStore;
use Mothtrap\Transport\SendResult;

/**
 * Sends one test exception and one test message, and prints the answer of
 * the server.
 */
final class TestCommand extends Command
{
    protected $signature = 'mothtrap:test';

    protected $description = 'Send a test exception and a test message to Mothtrap';

    public function handle(): int
    {
        $config = $this->laravel->make('config')->get('mothtrap');
        $config = is_array($config) ? $config : [];
        if (empty($config['url']) || empty($config['key'])) {
            $this->error('MOTHTRAP_URL or MOTHTRAP_KEY is empty. Set both in .env, then run php artisan config:clear.');

            return self::FAILURE;
        }

        // The command does not turn on an SDK that the app turned off (audit P14).
        if (! filter_var($config['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
            $this->error('MOTHTRAP_ENABLED is false, so the SDK sends nothing. Set MOTHTRAP_ENABLED=true, then run php artisan config:clear.');

            return self::FAILURE;
        }

        $logged = [];
        $options = ClientFactory::options($this->laravel, $config);
        // A fresh state: the test sends also in an outage pause of the app,
        // and also when an earlier refusal turned off the app client.
        $options['state_store'] = new MemoryStateStore();
        $options['mode'] = 'request';
        $options['sample_rate'] = 1.0;
        $options['before_send'] = null;
        $options['logger'] = static function (string $message) use (&$logged): void {
            $logged[] = $message;
        };
        unset($options['transport']);
        if ($this->laravel->bound(\Mothtrap\Transport\TransportInterface::class)) {
            $options['transport'] = $this->laravel->make(\Mothtrap\Transport\TransportInterface::class);
        }
        $client = new Client(new Options($options));
        $url = self::withoutUserInfo(rtrim(is_string($config['url']) ? $config['url'] : '', '/'));

        $this->line('Sending to ' . $url . '/api/ingest/v1/batch');
        $exceptionId = $client->captureException(
            new TestException('This is a test exception from php artisan mothtrap:test.'),
            ['type' => 'laravel.test_command', 'handled' => true],
        );
        $messageId = $client->captureMessage('This is a test message from php artisan mothtrap:test.', Level::Info);
        $results = $client->flush();

        $result = $results[0] ?? null;
        if (! $result instanceof SendResult) {
            $this->error('The SDK sent nothing.');
            foreach ($logged as $line) {
                $this->line($line);
            }

            return self::FAILURE;
        }

        if ($result->status === null) {
            $this->error(sprintf('The server gave no answer in %.2f seconds: %s', $result->seconds, (string) $result->message));
            $this->line('Make sure that MOTHTRAP_URL is correct and that this server can reach it.');
            $this->line('The app keeps working. It drops its events until the server answers again.');

            return self::FAILURE;
        }

        $this->line(sprintf('The server answered %d in %.2f seconds.', $result->status, $result->seconds));
        if ($result->seconds > HttpTransport::SLOW_SECONDS) {
            $this->warn(sprintf('The server is slow. When a send needs more than %d second, the app stops its sends for a short time and drops the events.', HttpTransport::SLOW_SECONDS));
        }
        if ($result->ok()) {
            $this->info(sprintf('The server accepted %d of %d items.', $result->accepted(), count($result->ids)));
            $this->line('Exception event id: ' . (string) $exceptionId);
            $this->line('Message event id: ' . (string) $messageId);
            if ($result->projectId !== null) {
                $this->line(sprintf('Open %s/projects/%d/issues?query=%s', $url, $result->projectId, rawurlencode('TestException')));
            }

            return self::SUCCESS;
        }

        $this->error(sprintf('The server refused the test with %d %s.', $result->status, (string) $result->code));
        if ($result->message !== null) {
            $this->line($result->message);
        }
        $this->line(self::fix($result->code, $result->status));

        return self::FAILURE;
    }

    /**
     * Removes the user name and the password from a URL, so the output does
     * not show them (audit P14).
     */
    private static function withoutUserInfo(string $url): string
    {
        return (string) preg_replace('#^([a-z][a-z0-9+.\-]*://)[^/@]*@#i', '$1', $url);
    }

    private static function fix(?string $code, int $status): string
    {
        return match ($code) {
            'missing_key', 'malformed_key' => 'Set MOTHTRAP_KEY to the server key of the project. It starts with mts_, or with rbs_ for a key from before the rename.',
            'invalid_key' => 'Copy the current server key from the Keys page of the project.',
            'key_disabled' => 'Turn the key on in the Keys page, or use another key.',
            'key_in_query' => 'Remove the key from MOTHTRAP_URL. The SDK sends it in a header.',
            'server_key_in_browser' => 'A proxy added an Origin header. A server key cannot send from a browser.',
            'unknown_version' => 'The server is older than v0.4.0. Upgrade the server.',
            'rate_limited', 'spool_full', 'too_many_failures' => 'Wait for the time in Retry-After, then try again.',
            'no_item_accepted' => 'Read the item errors of the answer. The server refused each item.',
            default => $status === 404
                ? 'The server is older than v0.4.0, or MOTHTRAP_URL is wrong.'
                : 'Read the answer of the server above.',
        };
    }
}
