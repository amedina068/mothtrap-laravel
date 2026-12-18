# mothtrap-laravel

Mothtrap (formerly rustybar) is a self-hosted error tracker. This package is the Laravel SDK of [Mothtrap](https://github.com/amedina068/mothtrap). It sends exceptions, log records, failed queue jobs and failed commands with the Mothtrap ingest protocol v1. It uses [`mothtrap/mothtrap-php`](https://github.com/amedina068/mothtrap-php).

> Packagist does not have `mothtrap/mothtrap-laravel` and `mothtrap/mothtrap-php` yet. [`docs/RELEASING.md`](docs/RELEASING.md) lists the steps before the first release.

## Support

| SDK | Protocol | Oldest server | PHP | Laravel |
|---|---|---|---|---|
| Unreleased (`main`) | 1.2 | v0.4.0 for events, v0.6.0 for deploys | 8.2 to 8.5 | 11, 12, 13 |
| 0.2.x | 1.1 | v0.4.0 | 8.2 to 8.5 | 11, 12, 13 |
| 0.1.x | 1.0 | v0.4.0 | 8.2 to 8.5 | 11, 12, 13 |

SDK 1.x keeps PHP 8.2 and Laravel 11. SDK 2.x drops them.

## Install

1. Install the package:

   ```sh
   composer require mothtrap/mothtrap-laravel
   ```

   Laravel finds the service provider and the `Mothtrap` facade. You do not edit `bootstrap/app.php` or `bootstrap/providers.php`.

2. Open the project in Mothtrap. Copy the server key (`mts_...`) from the Keys page.

3. Add the values to `.env` and to the secrets of the deploy:

   ```dotenv
   MOTHTRAP_URL=https://errors.example.com
   MOTHTRAP_KEY=mts_...
   ```

4. Add the log channel to `config/logging.php`, and add it to the `stack` channel:

   ```php
   'stack' => [
       'driver' => 'stack',
       'channels' => ['daily', 'mothtrap'],
   ],

   'mothtrap' => [
       'driver' => 'mothtrap',
       'level' => 'warning',
   ],
   ```

5. Send a test exception and a test message:

   ```sh
   php artisan mothtrap:test
   ```

   The command prints the answer of the server, the event ids and a link to the issues. If the server refuses the test, the command prints the error code and the fix, and exits with code 1. If `MOTHTRAP_ENABLED` is `false`, the command sends nothing and exits with code 1. The command prints the URL without a user name or a password.

To change more settings, publish the config file:

```sh
php artisan vendor:publish --tag=mothtrap-config
```

## Send a deploy

A deploy tells Mothtrap that a release went to an environment, and which commit it holds. Then Mothtrap knows the commit of each event of that release. A deploy needs Mothtrap server v0.6.0 or later (protocol 1.2).

Add the command to the deploy script, after the migrations and after `config:cache`:

```sh
php artisan mothtrap:deploy
```

The command sends one `deploy` item and prints one line:

```text
Mothtrap accepted the deploy of shop@2.4.0 to production, commit a1b2c3d of acme/shop.
```

| Option | Default |
|---|---|
| `--release` | The configured release: `MOTHTRAP_RELEASE`, else the short SHA of `.git/HEAD`. |
| `--environment` | The configured environment: `MOTHTRAP_ENVIRONMENT`, else `APP_ENV`. |
| `--commit` | `MOTHTRAP_COMMIT`, else the full SHA of `.git/HEAD`. A branch ref comes from its file, else from `.git/packed-refs`. |
| `--repository` | `MOTHTRAP_REPOSITORY`, else the `origin` URL of `.git/config` as `owner/name`. Both `git@github.com:acme/shop.git` and `https://github.com/acme/shop.git` give `acme/shop`. |
| `--name` | None. A label for people, for example `forge #123`. |
| `--url` | None. The page of the deploy in the deploy tool. |

The command reads the git files and runs no shell command. If the app has no `.git` folder and no `MOTHTRAP_COMMIT`, the deploy has no commit. The command then still sends the deploy and succeeds.

The command exits with code 0 when the server accepts the deploy. It exits with code 1 in these cases:

- `MOTHTRAP_URL` or `MOTHTRAP_KEY` is empty, or `MOTHTRAP_ENABLED` is `false`.
- The key is a browser key (`mtp_` or `rbp_`). Only a server key can send a deploy. The command sends no request.
- A value is not valid, for example `--commit=HEAD` or `--repository=https://github.com/acme/shop`. The command sends no request.
- The server refused the deploy. A server older than v0.6.0 answers `unsupported_item_type`, and the command says that deploys need v0.6.0 or later.

If a failed deploy must not stop the deploy script, add `|| true` after the command.

### Laravel Forge

Add the command at the end of the deploy script of the site:

```sh
$FORGE_PHP artisan migrate --force
$FORGE_PHP artisan config:cache
$FORGE_PHP artisan mothtrap:deploy --commit="$FORGE_DEPLOY_COMMIT" --name="forge"
```

### Envoyer

An Envoyer release has no `.git` folder. Thus give the commit from the hook variables, and set `MOTHTRAP_REPOSITORY=acme/shop` in the environment of the project.

Add a deployment hook after the step "Activate New Release":

```sh
cd {{ release }}
php artisan mothtrap:deploy --commit={{ sha }} --name="envoyer {{ time }}"
```

### GitHub Actions

Add a step after the deploy step. Use the same release as the app:

```yaml
- name: Send the deploy to Mothtrap
  env:
    MOTHTRAP_URL: ${{ secrets.MOTHTRAP_URL }}
    MOTHTRAP_KEY: ${{ secrets.MOTHTRAP_KEY }}
    MOTHTRAP_RELEASE: shop@${{ github.sha }}
    MOTHTRAP_COMMIT: ${{ github.sha }}
    MOTHTRAP_REPOSITORY: ${{ github.repository }}
  run: >-
    php artisan mothtrap:deploy
    --environment=production
    --name="github #${{ github.run_number }}"
    --url="${{ github.server_url }}/${{ github.repository }}/actions/runs/${{ github.run_id }}"
```

## What the package sends

| Source | Event |
|---|---|
| The exception handler | The package adds a `reportable` callback. Laravel applies `dontReport`, `report()` and the throttle rules before the SDK sees the exception. |
| The `mothtrap` log channel | Each record at or above the level of the channel. A record below the level becomes a breadcrumb. |
| Queue jobs | A failed job has `contexts.job` (name, id, queue, connection, attempts, max tries) and the job class as the transaction. Each job has its own scope, so the data of one job does not go into the next job. |
| Console commands | A failed command has `contexts.command` and the command name as the transaction. A failed scheduled task is sent with `contexts.schedule`. |
| HTTP requests | `transaction` is the method and the route template, for example `POST /checkout/{order}`. `contexts.framework` has the Laravel version, the route name, the route template and the controller action. |

One error makes one event. When the exception handler sends an exception, and Laravel also logs it to the `mothtrap` channel, the channel skips it.

The message of a `QueryException` has the SQL with the bindings. The package sends the message without the part that starts at ` (Connection: ` or ` (SQL: `. The message of the driver stays, and the scrubber filters the values in it, for example an email address.

Under Octane, each request starts with `Client::reset()`: the base scope, with no data and no pushed scope.

The package sends the events after the response, in the `terminate` phase. A queue worker sends after each job.

## Users and privacy

By default, the event has only `user.id`. The package reads `Auth::user()` when the event is captured. It does not start a session or an auth guard that the request did not use.

| Variable | Default | Effect |
|---|---|---|
| `MOTHTRAP_SEND_USER_EMAIL` | `false` | Sends `user.email`. |
| `MOTHTRAP_SEND_USER_NAME` | `false` | Sends `user.name` and `user.username`. |
| `MOTHTRAP_SEND_USER_IP` | `false` | Sends `user.ip_address` from `$request->ip()`, so the trusted proxies of the app apply. |

To choose the user fields yourself, give a resolver in a service provider:

```php
use Mothtrap\Laravel\Facades\Mothtrap;

Mothtrap::resolveUserUsing(fn ($user) => [
    'id' => $user->getAuthIdentifier(),
    'email' => $user->email,
]);
```

The options above still decide which fields leave the app.

The request data has only the header allow list (`Accept`, `Accept-Language`, `Content-Type`, `Content-Length`, `Host`, `Origin`, `Referer`, `User-Agent`, `X-Request-Id`, `X-Forwarded-For`), the query and no body. `X-Forwarded-For` needs `MOTHTRAP_SEND_USER_IP`. The scrubber removes the value of each sensitive key, such as `password`, `token` and `session`. It also removes secret values in free text, such as email addresses and tokens in exception and log messages. The "Privacy defaults" section of the [mothtrap-php README](https://github.com/amedina068/mothtrap-php#privacy-defaults) lists the rules.

## Breadcrumbs

| Key in `breadcrumbs` | Default | Breadcrumb |
|---|---|---|
| `logs` | on | Each log record. |
| `cache` | on | Cache hit, missed, written and forgotten, with the key. |
| `http_client` | on | Each call of the `Http` client: method, URL and status. The scrubber removes sensitive query values. |
| `routes` | on | The matched route. |
| `queue` | on | The start and the failure of each job. |
| `commands` | on | The start and the end of each command. |
| `queries` | off | Each SQL query, with the connection and the time. |
| `query_bindings` | off | The bindings of each query. This needs `queries`. |

## Configuration

| Key | Variable | Default |
|---|---|---|
| `url` | `MOTHTRAP_URL` | none. It must start with `https://`, or `http://` for an internal host (see [HTTP in Docker](#http-in-docker)). It must have no user name and no password. |
| `key` | `MOTHTRAP_KEY` | none |
| `enabled` | `MOTHTRAP_ENABLED` | `true` |
| `environment` | `MOTHTRAP_ENVIRONMENT` | `APP_ENV` |
| `release` | `MOTHTRAP_RELEASE` | The commit of `.git/HEAD`, read as a file |
| `sample_rate` | `MOTHTRAP_SAMPLE_RATE` | `1.0` |
| `send_user_email`, `send_user_name`, `send_user_ip` | see above | `false` |
| `request_body` | `MOTHTRAP_REQUEST_BODY` | `never` (`small` is 10 KiB or less, `always` is 64 KiB or less) |
| `request_headers` | | `[]`, more header names to send |
| `scrub_fields` | | `[]`, more key words to remove |
| `ignore_exceptions` | | `[]`, exception classes to drop |
| `in_app_include`, `in_app_exclude` | | `[]`, path prefixes relative to `base_path()` |
| `max_breadcrumbs` | | `50` |
| `before_send` | | `null`, an invokable class or a `[class, method]` pair |
| `timeout`, `connect_timeout` | | `2.0` and `1.0` seconds |
| `cache_store` | `MOTHTRAP_CACHE_STORE` | the default store |

The SDK sends nothing when `url` or `key` is empty. Each SDK problem goes to the PHP error log one time, with the prefix `[mothtrap]`.

### The release

Set the release in the deploy script, before `config:cache`:

```sh
export MOTHTRAP_RELEASE="$(git rev-parse --short HEAD)"
php artisan config:cache
```

Without this variable, the SDK reads the commit from `.git/HEAD`. The config cache keeps the value until the next `config:cache`.

### The send state

After a `429` answer or a refused key, the SDK stops the sends. It keeps this state in the Laravel cache, so all PHP workers stop together. A refused key stops the sends for 10 minutes. A `429` stops the sends for at most 300 seconds. If the cache fails, the state stays in the process.

`cache_store` (`MOTHTRAP_CACHE_STORE`) is the name of a store in `config/cache.php`. With `null`, the package uses the default store. Use a store that all workers of the app share, for example `redis`. The cache keys are `mothtrap.<hash>.disabled` and `mothtrap.<hash>.limits`. The hash is the SHA-1 of the URL and the key, so two apps on one Redis do not share the state.

### HTTP in Docker

The SDK sends the server key in each request, so it needs `https://` for a public host. An app in Docker often reaches Mothtrap by an internal name with no TLS. For example, the Compose service `mothtrap`:

```dotenv
MOTHTRAP_URL=http://mothtrap:8000
```

The SDK accepts `http://` for these internal hosts:

- `localhost`, and a name that ends in `.localhost`, `.test`, `.internal` or `.local`, for example `host.docker.internal`.
- A name with no dot, for example a Docker Compose service name.
- A loopback or private IPv4 address: `127.0.0.0/8`, `10.0.0.0/8`, `172.16.0.0/12` and `192.168.0.0/16`.
- The IPv6 loopback `::1`, or a unique local IPv6 address (`fc00::/7`).

Link-local addresses (`169.254.0.0/16`, `fe80::/10`) need `https://`, because cloud metadata services use them. The SDK reads the host from the URL text only. It does no DNS lookup. The section "HTTPS and internal hosts" of the [mothtrap-php README](https://github.com/amedina068/mothtrap-php#https-and-internal-hosts) gives all the rules.

## Tests of your app

Bind a `MemoryTransport` in a test, and read the events:

```php
use Mothtrap\Transport\MemoryTransport;
use Mothtrap\Transport\TransportInterface;

$transport = new MemoryTransport();
$this->app->instance(TransportInterface::class, $transport);
```

Or set `MOTHTRAP_ENABLED=false` in `phpunit.xml` to send nothing.

## Upgrade from rustybar-laravel 0.1

Version 0.2.0 renames the package. Protocol 1.1 changes only the names. The server key and the behavior stay the same.

1. Replace the package:

   ```sh
   composer remove rustybar/rustybar-laravel rustybar/rustybar-php
   composer require mothtrap/mothtrap-laravel
   ```

   Until Packagist has the packages, change the `vcs` entries in `composer.json` to `https://github.com/amedina068/mothtrap-laravel` and `https://github.com/amedina068/mothtrap-php`.

2. Change the namespace `Rustybar\` to `Mothtrap\` in the code of the app. The facade `Rustybar` is now `Mothtrap`.
3. In `config/logging.php`, change the channel driver `rustybar` to `mothtrap`. Laravel does not know the driver `rustybar` any more.
4. Rename the environment variables `RUSTYBAR_*` to `MOTHTRAP_*`, for example `RUSTYBAR_URL` to `MOTHTRAP_URL`.
5. If the app has `config/rustybar.php`, rename it to `config/mothtrap.php`, and change `Rustybar\Release` in it to `Mothtrap\Release`. As an alternative, delete it and run `php artisan vendor:publish --tag=mothtrap-config`.
6. The test command is now `php artisan mothtrap:test`. Run it.

Until version 1.0.0, the package keeps these fallbacks. Each one logs one warning when the app starts:

- `config/mothtrap.php` reads an old `RUSTYBAR_*` name when the `MOTHTRAP_*` name is not set. With a cached config, Laravel does not read `.env`, so the warning shows only for a variable of the process environment.
- When the app has `config/rustybar.php` and no `config/mothtrap.php`, the package reads the old file. The class `Rustybar\Release` stays, so the old file loads.

A server key that starts with `rbs_` stays valid. A new or rotated key starts with `mts_`.

## Move from rollbar-laravel

1. Install this package and set `MOTHTRAP_URL` and `MOTHTRAP_KEY`.
2. `MOTHTRAP_SEND_USER_EMAIL=true` replaces `capture_email => true`. The default resolver reads `Auth::user()`, so `person_fn` needs no replacement.
3. In `config/logging.php`, add the `mothtrap` channel and put it in place of `rollbar` in the `stack` channel.
4. Do not copy `max_nesting_depth`. The SDK stops at depth 5.
5. Run `php artisan mothtrap:test`.
6. One week later, run `composer remove rollbar/rollbar-laravel` and remove the `rollbar` channel.

The Mothtrap server keeps each rollbar-laravel issue when the app moves. The migration guide of Mothtrap (`docs/migrate/from-rollbar.md`) has the full steps.

## Troubleshooting

| Output | Fix |
|---|---|
| `MOTHTRAP_URL or MOTHTRAP_KEY is empty` | Set both in `.env`, then run `php artisan config:clear`. |
| `MOTHTRAP_ENABLED is false` | Set `MOTHTRAP_ENABLED=true`, then run `php artisan config:clear`. |
| `The URL must start with https://` | Use `https://` in `MOTHTRAP_URL`, or an internal host (see [HTTP in Docker](#http-in-docker)). |
| `The URL has user info` | Remove the user name and the password from `MOTHTRAP_URL`. |
| `missing_key`, `malformed_key` | Use the server key. It starts with `mts_`, or with `rbs_` for a key from before the rename. |
| `invalid_key` | Copy the current server key from the Keys page. |
| `key_disabled` | Turn the key on, or use another key. |
| `unknown_version`, or a plain `404` | The server is older than v0.4.0, or `MOTHTRAP_URL` is wrong. |
| `The request did not reach the server` | Make sure that this server can reach `MOTHTRAP_URL`. |
| `rate_limited` | Raise the limit of the key, or lower `MOTHTRAP_SAMPLE_RATE`. |
| `MOTHTRAP_KEY is empty` (from `mothtrap:deploy`) | Set `MOTHTRAP_KEY` to the server key, then run `php artisan config:clear`. |
| `The deploy has no release` | Set `MOTHTRAP_RELEASE`, or give `--release`. |
| `The key is a browser key` | Use the server key (`mts_`) for `mothtrap:deploy`. |
| `The deploy is not valid` | Correct the value. A commit SHA has 7 to 40 hex characters. A repository is `owner/name`, not a URL. |
| `Deploys need Mothtrap server v0.6.0 or later` | Upgrade the Mothtrap server, or remove the command from the deploy script. |

## Later versions

These features need a newer Mothtrap server, and come in a later SDK version:

- `->mothtrapMonitor()` on a scheduled task sends check-ins.

## Development

You need PHP 8.2 or later with Composer, Node 22.12 or later, and git.

```sh
git clone https://github.com/amedina068/mothtrap-laravel.git
cd mothtrap-laravel
composer install
scripts/fetch-protocol.sh
```

Composer gets `mothtrap/mothtrap-php` from its GitHub repo through the `vcs` entry in `composer.json`. When Packagist has `mothtrap/mothtrap-php`, remove that entry.

`mothtrap:deploy` needs `Mothtrap\Deploy`, which is not in a tagged version of `mothtrap/mothtrap-php` yet. Thus `composer.json` and the drivers in `contract/drivers/laravel-*` require `0.2.x-dev`, the `main` branch of `mothtrap-php`. The release changes this constraint to the new tag.

The pinned protocol tag has no deploy item. Until `.protocol-ref` names a tag of protocol 1.2, the deploy tests validate the batches against `tests/Fixtures/deploy-1.2.schema.json`. The reference server test of an accepted deploy runs only with a checkout of protocol 1.2 in `MOTHTRAP_PROTOCOL_DIR`.

`scripts/fetch-protocol.sh` clones the [mothtrap-protocol](https://github.com/amedina068/mothtrap-protocol) tag of `.protocol-ref` into `.mothtrap-protocol/`. The tests validate each batch against its JSON Schema and send batches to its reference server.

| Check | Command |
|---|---|
| Tests | `vendor/bin/phpunit` |
| Format | `vendor/bin/pint --test` |
| Static analysis (level max) | `vendor/bin/phpstan analyse` |
| Version and CHANGELOG | `php scripts/check-version.php` |
| Contract suite | `node .mothtrap-protocol/contract/runner/run.mjs --root .` |

The contract suite runs the `laravel-11`, `laravel-12` and `laravel-13` drivers of `contract/drivers/` against the scenarios of the pinned protocol tag. Each driver is a small Testbench app that installs this repo through a path repository.

To test with another Laravel version:

```sh
composer require "laravel/framework:11.*" "orchestra/testbench:9.*" --dev --no-update
composer update --with-all-dependencies
vendor/bin/phpunit
```

[`docs/RELEASING.md`](docs/RELEASING.md) describes the release to Packagist.

## License

MIT. See [LICENSE](LICENSE).
