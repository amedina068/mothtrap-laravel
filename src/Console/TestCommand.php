<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Sleep;
use Mothtrap\Client;
use Mothtrap\Laravel\ClientFactory;
use Mothtrap\Laravel\Integrations\UserList;
use Mothtrap\Laravel\MothtrapManager;
use Mothtrap\Level;
use Mothtrap\Options;
use Mothtrap\Transport\HttpTransport;
use Mothtrap\Transport\MemoryStateStore;
use Mothtrap\Transport\SendResult;
use Throwable;

/**
 * Sends one test exception and one test message, and prints the answer of
 * the server.
 */
final class TestCommand extends Command
{
    /** The command tries again for this time when the server does not know the key. */
    private const NEW_KEY_SECONDS = 8;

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
        if (! ClientFactory::isTurnedOn($config)) {
            $this->error('MOTHTRAP_ENABLED is false, so the SDK sends nothing. Set MOTHTRAP_ENABLED=true, then run php artisan config:clear.');

            return self::FAILURE;
        }

        $exitCode = $this->sendTest($config);
        $this->printStateOfApp();
        $this->printUserFields();

        return $exitCode;
    }

    /**
     * Says which user fields the events have, and which names of the list are
     * wrong. An event has no field for a wrong name, and nothing else says why.
     */
    private function printUserFields(): void
    {
        $manager = $this->laravel->make(MothtrapManager::class);
        $sendsAddress = $manager->client()->options->sendUserIp;
        if ($manager->eventUser()->hasResolver()) {
            $this->line('User fields: the callback of resolveUserUsing() chooses them.');

            return;
        }
        $config = $this->laravel->make('config');
        $list = UserList::from($config);
        if ($list === null) {
            $fields = $sendsAddress ? 'the id and the IP address' : 'the id';
            $this->line("User fields: the events have {$fields}. To choose more fields, set 'user' => ['id', 'username'] in the mothtrap channel of config/logging.php.");

            return;
        }
        $names = [];
        foreach (['id' => 'id'] + $list->attributes as $field => $attribute) {
            $names[] = $field === $attribute ? $field : "{$field} (attribute {$attribute})";
        }
        $this->line(sprintf('User fields: %s. The list is in %s.', implode(', ', $names), $list->source));
        if ($list->problem() !== null) {
            $this->warn($list->problem());
        }
        $unknown = $this->unknownAttributes($config, array_diff_assoc($list->attributes, ['id' => 'id'] + ($sendsAddress ? ['ip_address' => 'ip_address'] : [])));
        if ($unknown !== []) {
            $this->warn(sprintf('The user has no column and no accessor with these names, so the events do not have them: %s.', implode(', ', $unknown)));
        }
    }

    /**
     * The names that are not in the user table of the default guard. Empty when
     * the command cannot read the table.
     *
     * @param  array<string, string>  $attributes
     * @return list<string>
     */
    private function unknownAttributes(Repository $config, array $attributes): array
    {
        try {
            $guard = $config->get('auth.defaults.guard');
            $provider = is_string($guard) ? $config->get("auth.guards.{$guard}.provider") : null;
            $class = is_string($provider) ? $config->get("auth.providers.{$provider}.model") : null;
            $user = is_string($class) && is_subclass_of($class, Model::class) ? new $class() : null;
            $columns = $attributes === [] || $user === null ? [] : $user->getConnection()->getSchemaBuilder()->getColumnListing($user->getTable());
            if ($user === null || $columns === []) {
                return [];
            }

            return array_values(array_filter($attributes, static fn(string $name): bool => ! in_array($name, $columns, true) && ! $user->hasAnyGetMutator($name)));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  array<mixed>  $config
     */
    private function sendTest(array $config): int
    {
        $logged = [];
        $options = ClientFactory::options($this->laravel, $config);
        $options['mode'] = 'request';
        $options['sample_rate'] = 1.0;
        $options['before_send'] = null;
        foreach (['min_level', 'ignore_exceptions', 'ignore_messages', 'ignore_transactions', 'ignore_loggers'] as $option) {
            unset($options[$option]);
        }
        $options['logger'] = static function (string $message) use (&$logged): void {
            $logged[] = $message;
        };
        unset($options['transport']);
        if ($this->laravel->bound(\Mothtrap\Transport\TransportInterface::class)) {
            $options['transport'] = $this->laravel->make(\Mothtrap\Transport\TransportInterface::class);
        }
        $url = self::withoutUserInfo(rtrim(is_string($config['url']) ? $config['url'] : '', '/'));

        $this->line('Sending to ' . $url . '/api/ingest/v1/batch');
        [$client, $exceptionId, $messageId, $results] = self::send($options);
        // The server knows a new key only after some seconds.
        $end = hrtime(true) + self::NEW_KEY_SECONDS * 1_000_000_000;
        for ($attempt = 1; $attempt <= self::NEW_KEY_SECONDS && hrtime(true) < $end && ($results[0]->code ?? null) === 'invalid_key'; $attempt++) {
            if ($attempt === 1) {
                $this->line(sprintf('The server does not know the key. A new key can need 5 seconds, so the command tries again for %d seconds.', self::NEW_KEY_SECONDS));
            }
            Sleep::for(1)->second();
            $logged = [];
            [$client, $exceptionId, $messageId, $results] = self::send($options);
        }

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
        if ($result->ok() && $result->items !== []) {
            $this->info(sprintf('The server accepted %d of %d items.', $result->accepted(), count($result->ids)));
            $this->line('Exception event id: ' . (string) $exceptionId);
            $this->line('Message event id: ' . (string) $messageId);
            if ($result->projectId !== null) {
                $this->line(sprintf('Open %s/projects/%d/issues?query=%s', $url, $result->projectId, rawurlencode('TestException')));
            }

            return self::SUCCESS;
        }

        if ($result->code !== null) {
            $this->error(sprintf('The server refused the test with %d %s.', $result->status, $result->code));
        } else {
            $this->error('Mothtrap did not get the test.');
            $cause = $client->state()->waitFor('event')['cause'] ?? ServerAnswer::cause($logged);
            $this->line('Cause: ' . rtrim($cause, '.') . '.');
        }
        if ($result->message !== null) {
            $this->line($result->message);
        }
        foreach ($result->items as $item) {
            $error = is_array($item['error'] ?? null) ? $item['error'] : [];
            $this->line('Item error: ' . implode(' ', array_filter([$error['code'] ?? null, $error['message'] ?? null], is_string(...))));
        }
        $this->line(ServerAnswer::fix($result->code, $result->status));

        return self::FAILURE;
    }

    /**
     * Sends one exception and one message with a new client.
     *
     * @param  array<string, mixed>  $options
     * @return array{Client, string|null, string|null, list<SendResult>} The client, the two event ids and the results.
     */
    private static function send(array $options): array
    {
        // A fresh state: the test sends also in an outage pause of the app,
        // and also when an earlier refusal turned off the client.
        $client = new Client(new Options(['state_store' => new MemoryStateStore()] + $options));
        $exceptionId = $client->captureException(
            new TestException('This is a test exception from php artisan mothtrap:test.'),
            ['type' => 'laravel.test_command', 'handled' => true],
        );
        $messageId = $client->captureMessage('This is a test message from php artisan mothtrap:test.', Level::Info);

        return [$client, $exceptionId, $messageId, $client->flush()];
    }

    /**
     * The test has its own state, so it can pass while the app sends nothing.
     * The command reads the state of the app and does not change it.
     */
    private function printStateOfApp(): void
    {
        $wait = $this->laravel->make(Client::class)->state()->waitFor('event');
        if ($wait !== null) {
            $this->warn(sprintf('The app sends nothing until %s UTC, and it drops its events.', gmdate('Y-m-d H:i:s', (int) ceil($wait['until']))));
            $this->line(sprintf('Cause: %s, %s. This test does not end the wait.', $wait['kind'], $wait['cause']));
        }
        if (empty($this->laravel->make('config')->get('mothtrap.cache_store'))) {
            $this->line('This command sees only the send state of its own user. If PHP-FPM or a worker runs as another user, it has its own state.');
        }
    }

    /**
     * Removes the user name and the password from a URL, so the output does
     * not show them (audit P14).
     */
    private static function withoutUserInfo(string $url): string
    {
        return (string) preg_replace('#^([a-z][a-z0-9+.\-]*://)[^/@]*@#i', '$1', $url);
    }
}
