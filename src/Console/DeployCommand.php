<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Console;

use Closure;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Mothtrap\Client;
use Mothtrap\Deploy;
use Mothtrap\GitInfo;
use Mothtrap\Laravel\ClientFactory;
use Mothtrap\Options;
use Mothtrap\Transport\HttpTransport;
use Mothtrap\Transport\MemoryStateStore;
use Mothtrap\Transport\SendResult;

/**
 * Sends one deploy item (protocol 1.2) and prints the result. A deploy script
 * runs it after the new release is live.
 *
 * The exit code is 1 for a mistake that a person must correct, which the
 * command finds with no request. When the server does not answer or refuses
 * the deploy, the exit code is 0, because the release of the app is good. The
 * option --strict gives exit code 1 for these cases too.
 */
final class DeployCommand extends Command
{
    /** The refusals of the SDK itself. A person must correct the setup. */
    private const SETUP_CODES = ['browser_key', 'missing_url_or_key', 'malformed_key', 'invalid_url', 'sdk_disabled'];

    protected $signature = 'mothtrap:deploy
        {--environment= : The environment. The default is the configured environment, else APP_ENV.}
        {--release= : The release. The default is the configured release (MOTHTRAP_RELEASE, else the commit of .git/HEAD).}
        {--commit= : The commit SHA. The default is MOTHTRAP_COMMIT, else the commit of .git/HEAD.}
        {--repository= : The repository as owner/name. The default is MOTHTRAP_REPOSITORY, else the origin URL of .git/config.}
        {--name= : A label for people, for example "forge #123".}
        {--url= : The page of the deploy in the deploy tool.}
        {--strict : Exit with code 1 when the server does not answer or refuses the deploy.}';

    protected $description = 'Send a deploy to Mothtrap';

    public function handle(): int
    {
        $config = $this->laravel->make('config');
        $mothtrap = $config->get('mothtrap');
        $mothtrap = is_array($mothtrap) ? $mothtrap : [];

        if (empty($mothtrap['url'])) {
            $this->error('MOTHTRAP_URL is empty. Set it to the URL of the Mothtrap server, then run php artisan config:clear.');

            return self::FAILURE;
        }
        if (empty($mothtrap['key'])) {
            $this->error('MOTHTRAP_KEY is empty. Set it to the server key of the project (mts_...), then run php artisan config:clear.');

            return self::FAILURE;
        }
        // The command does not turn on an SDK that the app turned off (audit P14).
        if (! filter_var($mothtrap['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
            $this->error('MOTHTRAP_ENABLED is false, so the SDK sends nothing. Set MOTHTRAP_ENABLED=true, then run php artisan config:clear.');

            return self::FAILURE;
        }

        $release = $this->stringOption('release') ?? self::configuredRelease($mothtrap['release'] ?? null);
        if ($release === null) {
            $this->error('The deploy has no release. Set MOTHTRAP_RELEASE, or give --release.');

            return self::FAILURE;
        }
        $environment = $this->stringOption('environment')
            ?? self::nonEmpty($mothtrap['environment'] ?? null)
            ?? self::nonEmpty($config->get('app.env'))
            ?? 'production';

        $root = $this->laravel->basePath();
        $commit = $this->stringOption('commit') ?? GitInfo::detectCommit($root);
        // A repository without a commit gives no commit object, so the
        // command leaves it out.
        $repository = $commit === null ? null : ($this->stringOption('repository') ?? GitInfo::detectRepository($root));

        try {
            $deploy = new Deploy(
                release: $release,
                environment: $environment,
                commit: $commit,
                repository: $repository,
                name: $this->stringOption('name'),
                url: $this->stringOption('url'),
            );
        } catch (InvalidArgumentException $error) {
            $this->error('The deploy is not valid. ' . $error->getMessage());

            return self::FAILURE;
        }

        $options = ClientFactory::options($this->laravel, $mothtrap);
        // A fresh state: an outage pause or an earlier refusal of the app
        // client does not stop the deploy.
        $options['state_store'] = new MemoryStateStore();
        $logged = [];
        $options['logger'] = static function (string $message) use (&$logged): void {
            $logged[] = $message;
        };
        $result = (new Client(new Options($options)))->deploy($deploy);

        if (! $result->ok()) {
            $this->error('Mothtrap did not record this deploy. The release of your app is not affected.');
            // An answer with no code does not come from Mothtrap. The SDK
            // writes the cause to its log, for example a redirect.
            $hasNoCode = $result->send !== null && $result->send->code === null && $result->send->items === [];
            $this->line('Cause: ' . ($hasNoCode && $logged !== [] ? ServerAnswer::cause($logged) : $result->message));
            if ($hasNoCode && $result->send->status !== null) {
                $this->line(ServerAnswer::fix(null, $result->send->status));
            }
            if ($result->send !== null) {
                $this->line(self::answer($result->send));
            }
            $this->line('To send this deploy again, run the same command: php artisan mothtrap:deploy.');
            if ($result->send === null && in_array($result->code, self::SETUP_CODES, true)) {
                return self::FAILURE;
            }
            if ($this->option('strict')) {
                return self::FAILURE;
            }
            $this->line('The exit code is 0, so the deploy script continues. Use --strict to stop it.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Mothtrap accepted the deploy of %s to %s, %s.',
            $deploy->release,
            $deploy->environment,
            $deploy->commit === null
                ? 'with no commit'
                : 'commit ' . substr($deploy->commit, 0, 7) . ($deploy->repository !== null ? ' of ' . $deploy->repository : ''),
        ));
        if ($result->send !== null) {
            $this->line(self::answer($result->send));
            if ($result->send->seconds > HttpTransport::SLOW_SECONDS) {
                $this->warn(sprintf('The server is slow. When a send needs more than %d second, the app stops its sends for a short time and drops the events.', HttpTransport::SLOW_SECONDS));
            }
        }

        return self::SUCCESS;
    }

    private static function answer(SendResult $result): string
    {
        return $result->status === null
            ? sprintf('The server gave no answer in %.2f seconds.', $result->seconds)
            : sprintf('The server answered %d in %.2f seconds.', $result->status, $result->seconds);
    }

    private function stringOption(string $name): ?string
    {
        return self::nonEmpty($this->option($name));
    }

    private static function configuredRelease(mixed $release): ?string
    {
        if ($release instanceof Closure) {
            $release = $release();
        }

        return self::nonEmpty($release);
    }

    private static function nonEmpty(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
