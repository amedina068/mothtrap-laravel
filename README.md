# rustybar-laravel

The Laravel SDK of [rustybar](https://github.com/amedina068/rustybar), a self-hosted error tracker. It sends exceptions, log records, failed queue jobs and failed commands to the rustybar ingest protocol v1. It uses [`rustybar/rustybar-php`](https://github.com/amedina068/rustybar-php).

> Packagist does not have `rustybar/rustybar-laravel` and `rustybar/rustybar-php` yet. [`docs/RELEASING.md`](docs/RELEASING.md) lists the steps before the first release.

## Support

| SDK | Protocol | Oldest rustybar | PHP | Laravel |
|---|---|---|---|---|
| 0.1.x | 1.0 | v0.4.0 | 8.2 to 8.5 | 11, 12, 13 |

SDK 1.x keeps PHP 8.2 and Laravel 11. SDK 2.x drops them.

## Install

1. Install the package:

   ```sh
   composer require rustybar/rustybar-laravel
   ```

   Laravel finds the service provider and the `Rustybar` facade. You do not edit `bootstrap/app.php` or `bootstrap/providers.php`.

2. Open the project in rustybar. Copy the server key (`rbs_...`) from the Keys page.

3. Add the values to `.env` and to the secrets of the deploy:

   ```dotenv
   RUSTYBAR_URL=https://errors.example.com
   RUSTYBAR_KEY=rbs_...
   ```

4. Add the log channel to `config/logging.php`, and add it to the `stack` channel:

   ```php
   'stack' => [
       'driver' => 'stack',
       'channels' => ['daily', 'rustybar'],
   ],

   'rustybar' => [
       'driver' => 'rustybar',
       'level' => 'warning',
   ],
   ```

5. Send a test exception and a test message:

   ```sh
   php artisan rustybar:test
   ```

   The command prints the answer of the server, the event ids and a link to the issues. If the server refuses the test, the command prints the error code and the fix, and exits with code 1. If `RUSTYBAR_ENABLED` is `false`, the command sends nothing and exits with code 1. The command prints the URL without a user name or a password.

To change more settings, publish the config file:

```sh
php artisan vendor:publish --tag=rustybar-config
```

## What the package sends

| Source | Event |
|---|---|
| The exception handler | The package adds a `reportable` callback. Laravel applies `dontReport`, `report()` and the throttle rules before the SDK sees the exception. |
| The `rustybar` log channel | Each record at or above the level of the channel. A record below the level becomes a breadcrumb. |
| Queue jobs | A failed job has `contexts.job` (name, id, queue, connection, attempts, max tries) and the job class as the transaction. Each job has its own scope, so the data of one job does not go into the next job. |
| Console commands | A failed command has `contexts.command` and the command name as the transaction. A failed scheduled task is sent with `contexts.schedule`. |
| HTTP requests | `transaction` is the method and the route template, for example `POST /checkout/{order}`. `contexts.framework` has the Laravel version, the route name, the route template and the controller action. |

One error makes one event. When the exception handler sends an exception, and Laravel also logs it to the `rustybar` channel, the channel skips it.

The message of a `QueryException` has the SQL with the bindings. The package sends the message without the part that starts at ` (Connection: ` or ` (SQL: `. The message of the driver stays, and the scrubber filters the values in it, for example an email address.

Under Octane, each request starts with `Client::reset()`: the base scope, with no data and no pushed scope.

The package sends the events after the response, in the `terminate` phase. A queue worker sends after each job.

## Users and privacy

By default, the event has only `user.id`. The package reads `Auth::user()` when the event is captured. It does not start a session or an auth guard that the request did not use.

| Variable | Default | Effect |
|---|---|---|
| `RUSTYBAR_SEND_USER_EMAIL` | `false` | Sends `user.email`. |
| `RUSTYBAR_SEND_USER_NAME` | `false` | Sends `user.name` and `user.username`. |
| `RUSTYBAR_SEND_USER_IP` | `false` | Sends `user.ip_address` from `$request->ip()`, so the trusted proxies of the app apply. |

To choose the user fields yourself, give a resolver in a service provider:

```php
use Rustybar\Laravel\Facades\Rustybar;

Rustybar::resolveUserUsing(fn ($user) => [
    'id' => $user->getAuthIdentifier(),
    'email' => $user->email,
]);
```

The options above still decide which fields leave the app.

The request data has only the header allow list (`Accept`, `Accept-Language`, `Content-Type`, `Content-Length`, `Host`, `Origin`, `Referer`, `User-Agent`, `X-Request-Id`, `X-Forwarded-For`), the query and no body. `X-Forwarded-For` needs `RUSTYBAR_SEND_USER_IP`. The scrubber removes the value of each sensitive key, such as `password`, `token` and `session`. It also removes secret values in free text, such as email addresses and tokens in exception and log messages. The "Privacy defaults" section of the [rustybar-php README](https://github.com/amedina068/rustybar-php#privacy-defaults) lists the rules.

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
| `url` | `RUSTYBAR_URL` | none. It must start with `https://`, or `http://` for an internal host (see [HTTP in Docker](#http-in-docker)). It must have no user name and no password. |
| `key` | `RUSTYBAR_KEY` | none |
| `enabled` | `RUSTYBAR_ENABLED` | `true` |
| `environment` | `RUSTYBAR_ENVIRONMENT` | `APP_ENV` |
| `release` | `RUSTYBAR_RELEASE` | The commit of `.git/HEAD`, read as a file |
| `sample_rate` | `RUSTYBAR_SAMPLE_RATE` | `1.0` |
| `send_user_email`, `send_user_name`, `send_user_ip` | see above | `false` |
| `request_body` | `RUSTYBAR_REQUEST_BODY` | `never` (`small` is 10 KiB or less, `always` is 64 KiB or less) |
| `request_headers` | | `[]`, more header names to send |
| `scrub_fields` | | `[]`, more key words to remove |
| `ignore_exceptions` | | `[]`, exception classes to drop |
| `in_app_include`, `in_app_exclude` | | `[]`, path prefixes relative to `base_path()` |
| `max_breadcrumbs` | | `50` |
| `before_send` | | `null`, an invokable class or a `[class, method]` pair |
| `timeout`, `connect_timeout` | | `2.0` and `1.0` seconds |
| `cache_store` | `RUSTYBAR_CACHE_STORE` | the default store |

The SDK sends nothing when `url` or `key` is empty. Each SDK problem goes to the PHP error log one time, with the prefix `[rustybar]`.

### The release

Set the release in the deploy script, before `config:cache`:

```sh
export RUSTYBAR_RELEASE="$(git rev-parse --short HEAD)"
php artisan config:cache
```

Without this variable, the SDK reads the commit from `.git/HEAD`. The config cache keeps the value until the next `config:cache`.

### The send state

After a `429` answer or a refused key, the SDK stops the sends. It keeps this state in the Laravel cache, so all PHP workers stop together. A refused key stops the sends for 10 minutes. A `429` stops the sends for at most 300 seconds. If the cache fails, the state stays in the process.

`cache_store` (`RUSTYBAR_CACHE_STORE`) is the name of a store in `config/cache.php`. With `null`, the package uses the default store. Use a store that all workers of the app share, for example `redis`. The cache keys are `rustybar.<hash>.disabled` and `rustybar.<hash>.limits`. The hash is the SHA-1 of the URL and the key, so two apps on one Redis do not share the state.

### HTTP in Docker

The SDK sends the server key in each request, so it needs `https://` for a public host. An app in Docker often reaches rustybar by an internal name with no TLS. For example, the Compose service `rustybar`:

```dotenv
RUSTYBAR_URL=http://rustybar:8000
```

The SDK accepts `http://` for these internal hosts:

- `localhost`, and a name that ends in `.localhost`, `.test`, `.internal` or `.local`, for example `host.docker.internal`.
- A name with no dot, for example a Docker Compose service name.
- A loopback or private IPv4 address: `127.0.0.0/8`, `10.0.0.0/8`, `172.16.0.0/12` and `192.168.0.0/16`.
- The IPv6 loopback `::1`, or a unique local IPv6 address (`fc00::/7`).

Link-local addresses (`169.254.0.0/16`, `fe80::/10`) need `https://`, because cloud metadata services use them. The SDK reads the host from the URL text only. It does no DNS lookup. The section "HTTPS and internal hosts" of the [rustybar-php README](https://github.com/amedina068/rustybar-php#https-and-internal-hosts) gives all the rules.

## Tests of your app

Bind a `MemoryTransport` in a test, and read the events:

```php
use Rustybar\Transport\MemoryTransport;
use Rustybar\Transport\TransportInterface;

$transport = new MemoryTransport();
$this->app->instance(TransportInterface::class, $transport);
```

Or set `RUSTYBAR_ENABLED=false` in `phpunit.xml` to send nothing.

## Move from rollbar-laravel

1. Install this package and set `RUSTYBAR_URL` and `RUSTYBAR_KEY`.
2. `RUSTYBAR_SEND_USER_EMAIL=true` replaces `capture_email => true`. The default resolver reads `Auth::user()`, so `person_fn` needs no replacement.
3. In `config/logging.php`, add the `rustybar` channel and put it in place of `rollbar` in the `stack` channel.
4. Do not copy `max_nesting_depth`. The SDK stops at depth 5.
5. Run `php artisan rustybar:test`.
6. One week later, run `composer remove rollbar/rollbar-laravel` and remove the `rollbar` channel.

The rustybar server keeps each rollbar-laravel issue when the app moves. The migration guide of rustybar (`docs/migrate/from-rollbar.md`) has the full steps.

## Troubleshooting

| Output | Fix |
|---|---|
| `RUSTYBAR_URL or RUSTYBAR_KEY is empty` | Set both in `.env`, then run `php artisan config:clear`. |
| `RUSTYBAR_ENABLED is false` | Set `RUSTYBAR_ENABLED=true`, then run `php artisan config:clear`. |
| `The URL must start with https://` | Use `https://` in `RUSTYBAR_URL`, or an internal host (see [HTTP in Docker](#http-in-docker)). |
| `The URL has user info` | Remove the user name and the password from `RUSTYBAR_URL`. |
| `missing_key`, `malformed_key` | Use the server key. It starts with `rbs_`. |
| `invalid_key` | Copy the current server key from the Keys page. |
| `key_disabled` | Turn the key on, or use another key. |
| `unknown_version`, or a plain `404` | The rustybar server is older than v0.4.0, or `RUSTYBAR_URL` is wrong. |
| `The request did not reach the server` | Make sure that this server can reach `RUSTYBAR_URL`. |
| `rate_limited` | Raise the limit of the key, or lower `RUSTYBAR_SAMPLE_RATE`. |

## Later versions

These features need a newer rustybar server, and come in a later SDK version:

- `php artisan rustybar:deploy` sends a `deploy` item (protocol 1.1, rustybar v0.5).
- `->rustybarMonitor()` on a scheduled task sends check-ins (protocol 1.2, rustybar v0.6).

## Development

You need PHP 8.2 or later with Composer, Node 22.12 or later, and git.

```sh
git clone https://github.com/amedina068/rustybar-laravel.git
cd rustybar-laravel
composer install
scripts/fetch-protocol.sh
```

Composer gets `rustybar/rustybar-php` from its GitHub repo through the `vcs` entry in `composer.json`. When Packagist has `rustybar/rustybar-php`, remove that entry.

`scripts/fetch-protocol.sh` clones the [rustybar-protocol](https://github.com/amedina068/rustybar-protocol) tag of `.protocol-ref` into `.rustybar-protocol/`. The tests validate each batch against its JSON Schema and send batches to its reference server.

| Check | Command |
|---|---|
| Tests | `vendor/bin/phpunit` |
| Format | `vendor/bin/pint --test` |
| Static analysis (level max) | `vendor/bin/phpstan analyse` |
| Version and CHANGELOG | `php scripts/check-version.php` |
| Contract suite | `node .rustybar-protocol/contract/runner/run.mjs --root .` |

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
