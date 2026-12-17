<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Console;

use Illuminate\Console\Command;
use Rustybar\Client;
use Rustybar\Laravel\ClientFactory;
use Rustybar\Level;
use Rustybar\Options;
use Rustybar\Transport\MemoryStateStore;
use Rustybar\Transport\SendResult;

/**
 * Sends one test exception and one test message, and prints the answer of
 * the server.
 */
final class TestCommand extends Command
{
    protected $signature = 'rustybar:test';

    protected $description = 'Send a test exception and a test message to rustybar';

    public function handle(): int
    {
        $config = $this->laravel->make('config')->get('rustybar');
        $config = is_array($config) ? $config : [];
        if (empty($config['url']) || empty($config['key'])) {
            $this->error('RUSTYBAR_URL or RUSTYBAR_KEY is empty. Set both in .env, then run php artisan config:clear.');

            return self::FAILURE;
        }

        // The command does not turn on an SDK that the app turned off (audit P14).
        if (! filter_var($config['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
            $this->error('RUSTYBAR_ENABLED is false, so the SDK sends nothing. Set RUSTYBAR_ENABLED=true, then run php artisan config:clear.');

            return self::FAILURE;
        }

        $logged = [];
        $options = ClientFactory::options($this->laravel, $config);
        // A fresh state: the test sends also when an earlier refusal turned
        // off the app client. One request, with no retry.
        $options['state_store'] = new MemoryStateStore();
        $options['mode'] = 'request';
        $options['sample_rate'] = 1.0;
        $options['before_send'] = null;
        $options['logger'] = static function (string $message) use (&$logged): void {
            $logged[] = $message;
        };
        unset($options['transport']);
        if ($this->laravel->bound(\Rustybar\Transport\TransportInterface::class)) {
            $options['transport'] = $this->laravel->make(\Rustybar\Transport\TransportInterface::class);
        }
        $client = new Client(new Options($options));
        $url = self::withoutUserInfo(rtrim(is_string($config['url']) ? $config['url'] : '', '/'));

        $this->line('Sending to ' . $url . '/api/ingest/v1/batch');
        $exceptionId = $client->captureException(
            new TestException('This is a test exception from php artisan rustybar:test.'),
            ['type' => 'laravel.test_command', 'handled' => true],
        );
        $messageId = $client->captureMessage('This is a test message from php artisan rustybar:test.', Level::Info);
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
            $this->error('The request did not reach the server: ' . (string) $result->message);
            $this->line('Make sure that RUSTYBAR_URL is correct and that this server can reach it.');

            return self::FAILURE;
        }

        $this->line(sprintf('The server answered %d.', $result->status));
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
            'missing_key', 'malformed_key' => 'Set RUSTYBAR_KEY to the server key of the project. It starts with rbs_.',
            'invalid_key' => 'Copy the current server key from the Keys page of the project.',
            'key_disabled' => 'Turn the key on in the Keys page, or use another key.',
            'key_in_query' => 'Remove the key from RUSTYBAR_URL. The SDK sends it in a header.',
            'server_key_in_browser' => 'A proxy added an Origin header. A server key cannot send from a browser.',
            'unknown_version' => 'The rustybar server is older than v0.4.0. Upgrade the server.',
            'rate_limited', 'spool_full', 'too_many_failures' => 'Wait for the time in Retry-After, then try again.',
            'no_item_accepted' => 'Read the item errors of the answer. The server refused each item.',
            default => $status === 404
                ? 'The rustybar server is older than v0.4.0, or RUSTYBAR_URL is wrong.'
                : 'Read the answer of the server above.',
        };
    }
}
