# mothtrap-laravel

The Laravel SDK of [Mothtrap](https://mothtrap.amedina.me), a self-hosted error tracker. It sends the exceptions, the log lines, the failed jobs and the failed commands of a Laravel app to your Mothtrap server.

[Packagist](https://packagist.org/packages/mothtrap/mothtrap-laravel) · [Mothtrap server](https://github.com/amedina068/mothtrap) · [Website](https://mothtrap.amedina.me) · [CLI](https://github.com/amedina068/mothtrap-cli) · [Protocol](https://github.com/amedina068/mothtrap-protocol) · Other SDKs: [PHP](https://github.com/amedina068/mothtrap-php), [JavaScript](https://github.com/amedina068/mothtrap-js), [Python](https://github.com/amedina068/mothtrap-python), [Rust](https://github.com/amedina068/mothtrap-rust), [Go](https://github.com/amedina068/mothtrap-go)

## Install

```sh
composer require mothtrap/mothtrap-laravel
```

Laravel finds the service provider and the `Mothtrap` facade. You do not edit `bootstrap/app.php`.

## Quick start

1. In Mothtrap, open the **Keys** page of the project and copy the server key (`mts_...`). Mothtrap shows a server key one time. If you do not have the key, click **Rotate** to get a new one. The old key then stops.
2. Add the URL and the key to `.env`:

   ```dotenv
   MOTHTRAP_URL=https://errors.example.com
   MOTHTRAP_KEY=mts_...
   ```

Mothtrap now gets the exceptions. To send the log lines too:

1. Add the channel to `channels` in `config/logging.php`:

   ```php
   'mothtrap' => [
       'driver' => 'mothtrap',
       'level' => 'warning',
   ],
   ```

2. Add the channel to the stack in `.env`. Keep your other channels, for example `daily`:

   ```dotenv
   LOG_CHANNEL=stack
   LOG_STACK=single,mothtrap
   ```

   If the `stack` channel of your app has a fixed list, add `'mothtrap'` to that list.

On each server, set the same variables. Then run `php artisan config:cache`.

CAUTION: The server key is a secret. Never put it in a `VITE_` variable.

## Make sure that it works

1. Send a test exception and a test message:

   ```sh
   php artisan mothtrap:test
   ```

   The command prints the answer of the server and a link to the issues. If the test fails, it prints the cause and the fix, and exits with code 1. If the key is new, the command tries again for 8 seconds. It also shows which [user fields](#identify-the-user) the events have.

2. Test the log channel. The first command does not use it:

   ```sh
   php artisan tinker --execute 'Log::warning("The log channel works on ".gethostname());'
   ```

The line must be in the issues of the project. If it is not there, look at `LOG_STACK` on that server, then run `php artisan config:cache`.

Run both commands as the user of PHP-FPM. Another user does not see the [outage pause](#when-mothtrap-is-down) of the web app.

## Identify the user

The package finds the logged-in user of Laravel and sends the id and the IP address. To send more, add the key `user` to the `mothtrap` channel in `config/logging.php`:

```php
'mothtrap' => [
    'driver' => 'mothtrap',
    'level' => 'warning',
    'user' => ['id', 'username'],
],
```

Your app decides. Each field in the list goes out, and no other option is necessary:

- The names are attributes or accessors of your user model. If your model has another name for a field, write the field first: `'username' => 'nickname'`.
- Mothtrap knows `id`, `username`, `email` and `name`. Each other name goes to `user.data`, for example `plan` or `phone`.
- The list applies to all the events, also to exceptions, jobs and commands that do not use the channel. You do not need the channel in `LOG_STACK` for this.
- The first `mothtrap` channel with the key `user` gives the list. A `stack` channel has no list of its own. With no such channel, the key `user` in `config/mothtrap.php` applies.
- The id always goes out, also with an empty list.
- Passwords, tokens and other credentials become `[Filtered]`.
- The package makes no query for an event. A relation, a column that your query did not load, or an accessor or a cast that makes a query gives no field.

To see the names that your user model does not have, run `php artisan mothtrap:test`.

### Identify the user in code

If a list is not sufficient, choose the fields in `boot()` of a service provider:

```php
use App\Models\User;
use Mothtrap\Laravel\Facades\Mothtrap;

Mothtrap::resolveUserUsing(fn (User $user): array => [
    'id' => $user->id,
    'username' => $user->username,
    'plan' => $user->isPaying() ? 'paid' : 'free',
]);
```

If the callback returns `null`, the event has no user. If it throws, the event has the id and the IP address.

If your app has no Laravel login, for example in a webhook, set the user of the next events:

```php
use Mothtrap\Laravel\Facades\Mothtrap;

Mothtrap::setUser(['id' => $customer->id, 'username' => $customer->username]);
```

`setUser()` wins over the callback, and the callback wins over the list. `setUser(null)` removes the user. A model gives only its id: `setUser($customer)` does not send its other attributes.

The user of one request, job or scheduled task is never in the events of the next one.

### Give the user to the browser

`Mothtrap::currentUser()` returns the same fields, or `null` with no user. So your app has one list for the backend and the frontend. In a Blade layout:

```blade
<script>
    window.mothtrapUser = @json(Mothtrap::currentUser());
</script>
```

Then give it to the [browser SDK](https://github.com/amedina068/mothtrap-js) with `setUser(window.mothtrapUser)`.

CAUTION: Do not do this in a page that a cache keeps for all the users. If the app did not load the user, this method loads it with one query.

## Tests of your app

If `.env` has the URL and the key, `php artisan test` sends real events. To send nothing, set this variable in `phpunit.xml`:

```xml
<env name="MOTHTRAP_ENABLED" value="false"/>
```

To read the events in a test, leave the package on, and bind the `MemoryTransport` in `register()` of a service provider:

```php
use Mothtrap\Transport\MemoryTransport;
use Mothtrap\Transport\TransportInterface;

// app/Providers/AppServiceProvider.php
public function register(): void
{
    if ($this->app->runningUnitTests()) {
        $this->app->singleton(TransportInterface::class, MemoryTransport::class);
    }
}
```

```php
use Mothtrap\Laravel\Facades\Mothtrap;
use Mothtrap\Transport\TransportInterface;

$this->get('/broken')->assertStatus(500);

Mothtrap::flush();
$events = $this->app->make(TransportInterface::class)->events();
$this->assertSame('RuntimeException', $events[0]['exceptions'][0]['type']);
```

## What the package sends

| Source | Event |
|---|---|
| Exceptions | Each exception that Laravel reports. `dontReport`, `ShouldntReport` and `throttle()` apply first. |
| The `mothtrap` log channel | Each record at or above the level of the channel. A lower record becomes a breadcrumb. |
| Queue jobs | A job that throws, calls `$this->fail()` or reaches its timeout, with the name, the queue and the attempts. |
| Commands and scheduled tasks | A failed command or task. |

One error makes one event, also when Laravel reports it and logs it. The transaction is the route template, the command, the job class or the Livewire component, for example `POST /checkout/{order}`.

To send an exception that you catch, call `report($exception)`. For the rest, use the facade:

```php
use Mothtrap\Laravel\Facades\Mothtrap;
use Mothtrap\Scope;

Mothtrap::configureScope(function (Scope $scope): void {
    $scope->setTag('tenant', 'acme');
    $scope->setContext('order', ['id' => 7]);
});
Mothtrap::captureMessage('Order {order} failed', 'warning', ['order' => 7]);
```

A model in a log line gives only its class name and its key. If you need an attribute, log it: `['email' => $user->email]`. An API resource, or a DTO with `JsonSerializable`, `Arrayable` or `Jsonable`, gives only its class name. If you need its data, log the array:

```php
use Illuminate\Support\Facades\Log;

Log::warning('Order refused', ['order' => $dto->toArray()]);
```

[Events](https://github.com/amedina068/mothtrap-laravel/blob/main/docs/events.md) has the data of each source and the rules for SQL, Blade frames and exceptions in log lines.

### Daemons

`queue:work`, Horizon and Octane need no code. In your own daemon, or in a message handler of Laravel Reverb, call `reset()` before each message and `flush()` after it:

```php
use Mothtrap\Laravel\Facades\Mothtrap;

while ($message = $consumer->next()) {
    Mothtrap::reset();
    $handler->handle($message);
    Mothtrap::flush();
}
```

`reset()` removes the data of `setUser()`, the tags and the breadcrumbs. It also forgets the logged-in user, because the guard of Laravel keeps the user of the last message. If your daemon has a service user, set it after each `reset()`, with `Auth::setUser($service)` or `Mothtrap::setUser(['id' => $service->id])`.

Without `reset()`, an event can have the data of an earlier message. Without `flush()`, the events wait in the buffer. A `SIGTERM` with no handler loses the events in the buffer. Handle the signal with `$this->trap()` and end the loop.

## Configuration

To change the keys with no variable, publish `config/mothtrap.php`:

```sh
php artisan vendor:publish --tag=mothtrap-config
```

| Key | Variable | Default | Effect |
|---|---|---|---|
| `url` | `MOTHTRAP_URL` | none | The base URL of the Mothtrap server. See [HTTP in Docker](#http-in-docker). |
| `key` | `MOTHTRAP_KEY` | none | The server key of the project. |
| `enabled` | `MOTHTRAP_ENABLED` | `true` | `false` turns off all sends. |
| `environment` | `MOTHTRAP_ENVIRONMENT` | `APP_ENV` | The environment of the events. |
| `release` | `MOTHTRAP_RELEASE` | the commit of `.git/HEAD` | The release of the events. The config cache keeps the value. |
| `dist` | | `null` | The build of the release. |
| `server_name` | `MOTHTRAP_SERVER_NAME` | the host name | The server name in the events. `false` sends no name. |
| `tags` | | `[]` | Tags for all events, for example `['region' => 'mx']`. |
| `debug` | `MOTHTRAP_DEBUG` | `false` | Logs the cause for each event that does not go out. |
| `min_level` | `MOTHTRAP_MIN_LEVEL` | `null` | The lowest level that goes out: `debug`, `info`, `warning`, `error`, `critical` or `fatal`. |
| `ignore_exceptions` | | `[]` | Class names. The subclasses count too. |
| `ignore_messages` | | `[]` | Parts of the message. |
| `ignore_transactions` | | `[]` | Routes, commands, job classes and components, for example `GET /up`. |
| `ignore_loggers` | | `[]` | Names of log channels. |
| `sample_rate` | `MOTHTRAP_SAMPLE_RATE` | `1.0` | The share of the events that go out, from 0 to 1. |
| `before_send` | | `null` | A class that changes or drops each event. See [Choose what to report](#choose-what-to-report). |
| `before_breadcrumb` | | `null` | A class that changes or drops each breadcrumb. |
| `user` | | `null` | The user fields that go out. The key `user` of the log channel wins. See [Identify the user](#identify-the-user). |
| `send_user_email` | | `false` | Sends the email of the logged-in user. It acts only when your app chooses no fields. |
| `send_user_name` | | `false` | Sends the `name` and the `username` of the logged-in user. It acts only when your app chooses no fields. |
| `send_user_ip` | | `true` | Sends the IP address of the visitor, from `$request->ip()`. The trusted proxies of your app apply. |
| `send_app_context` | `MOTHTRAP_SEND_APP_CONTEXT` | `true` | Sends `context()` of the exceptions and the visible data of the `Context` facade. |
| `send_exception_properties` | `MOTHTRAP_SEND_EXCEPTION_PROPERTIES` | `false` | Sends the public properties of an exception. |
| `request_body` | `MOTHTRAP_REQUEST_BODY` | `never` | `never`, `small` (10 KiB or less) or `always` (64 KiB or less). |
| `request_headers` | | `[]` | More request headers to send. |
| `include_frame_vars` | | `false` | Sends the arguments of each call. They can have personal data. |
| `scrub` | | `true` | Replaces secrets with `[Filtered]` before the send. |
| `scrub_fields` | | `[]` | More key names to filter. |
| `scrub_allow` | | `[]` | Exact key names that the scrubber keeps, for example `cookie_consent`. |
| `attach_stacktrace` | `MOTHTRAP_ATTACH_STACKTRACE` | `false` | Adds the call stack to each log line. |
| `context_lines` | | `5` | The source lines before and after each frame line, from 0 to 5. |
| `in_app_include` | | `[]` | Path prefixes of the frames that are in your app, relative to `base_path()`. |
| `in_app_exclude` | | `[]` | Path prefixes of the frames that are not in your app. |
| `breadcrumbs` | | see [Breadcrumbs](#breadcrumbs) | The automatic breadcrumbs. |
| `max_breadcrumbs` | | `50` | The breadcrumbs that an event keeps, from 0 to 100. |
| `mode` | `MOTHTRAP_MODE` | `auto` | The moment of the send. See [Sending](https://github.com/amedina068/mothtrap-laravel/blob/main/docs/sending.md). |
| `timeout` | | `2.0` | The time limit of one send, in seconds. The maximum is 2.0. |
| `connect_timeout` | | `1.0` | The time limit of the connection, in seconds. The maximum is 1.0. |
| `outage_pause` | | `60` | The length of the outage pause, in seconds. |
| `max_buffer_items` | | `500` | The events that the buffer keeps. A full buffer drops the new events. |
| `max_buffer_bytes` | | `5 * 1024 * 1024` | The bytes of JSON that the buffer keeps. |
| `compress` | | `true` | Compresses a body larger than 1 KiB with gzip. |
| `cache_store` | `MOTHTRAP_CACHE_STORE` | `null` | A store of `config/cache.php` that shares the outage pause between servers. |

You can also add `project_root`, `flush_after_response`, `logger`, `http_client`, `state_store` and `transport`. The [mothtrap-php README](https://github.com/amedina068/mothtrap-php#options) describes them.

- With no `url` or no `key`, the package sends nothing.
- If another value is not valid, its default applies. A `before_send` or `scrub_fields` that is not valid turns the package off, because these keys protect your data.
- The package logs one line for each wrong value and for each key that has no effect.

CAUTION: If you set `cache_store`, use a store with a short `timeout` and `read_timeout`. PHP cannot stop a cache call that hangs. With the default settings of Laravel, a Redis server that does not answer can cost 60 seconds.

### Breadcrumbs

| Key in `breadcrumbs` | Default | Breadcrumb |
|---|---|---|
| `logs` | `true` | Each log record. |
| `cache` | `true` | Cache hit, missed, written and forgotten, with the key. The package removes IP addresses, session ids and hashes from the key. |
| `http_client` | `true` | Each call of the `Http` client. |
| `routes` | `true` | The matched route. |
| `queue` | `true` | The start and the failure of each job. |
| `commands` | `true` | The start and the end of each command. |
| `queries` | `false` | Each SQL query, with the connection and the time. |
| `query_bindings` | `false` | The bindings of each query. This needs `queries`. |

### The release

Set the release in the deploy script, before `config:cache`:

```sh
export MOTHTRAP_RELEASE="$(git rev-parse --short HEAD)"
php artisan config:cache
```

### HTTP in Docker

The URL must start with `https://`, because each request has the server key. For an internal host, you can use `http://`, for example the Docker Compose service `mothtrap`:

```dotenv
MOTHTRAP_URL=http://mothtrap:8080
```

[HTTPS and internal hosts](https://github.com/amedina068/mothtrap-php#https-and-internal-hosts) lists the internal hosts. The URL must have no user name and no password.

## Choose what to report

The rules of your app apply first, for example `dontReport` and the `level` of the log channel. Then the package applies the keys of `config/mothtrap.php`:

```php
'min_level' => 'warning',
'ignore_transactions' => ['GET /up', 'App\Jobs\Admin\*'],
'ignore_messages' => ['Connection reset by peer', '/^timeout/i'],
'ignore_loggers' => ['payments'],
```

A message matches when it contains the text. A transaction or a logger must be equal to the text, and `*` stands for any characters. A text between two `/` is a regular expression.

To use a `stack` channel in `ignore_loggers`, give the channel a `name` in `config/logging.php`:

```php
'payments' => [
    'driver' => 'stack',
    'name' => 'payments',
    'channels' => ['daily', 'mothtrap'],
],
```

To decide with your own code, write an invokable class:

```php
namespace App\Support;

use Throwable;

final class OnlyPaidPlans
{
    public function __invoke(array $event, ?Throwable $exception): ?array
    {
        return ($event['tags']['plan'] ?? null) === 'free' ? null : $event;
    }
}
```

Then give its name in `config/mothtrap.php`:

```php
'before_send' => App\Support\OnlyPaidPlans::class,
```

If an event is missing, set `MOTHTRAP_DEBUG=true` and read the cause in the PHP error log.

## Privacy

- The package sends the id of the user and the IP address of the visitor. To keep the address out, set `send_user_ip` to `false`. Your app [chooses the other fields](#identify-the-user).
- The package sends no request body, no cookies, no `Authorization` header and no arguments of the calls.
- The package sends the data of `context()` and of the `Context` facade. If this data must not leave the app, set `MOTHTRAP_SEND_APP_CONTEXT=false`. The hidden data of `Context` never goes out.
- The values in the SQL of a `QueryException` become `?`, and its message has no bindings.
- The scrubber replaces passwords, tokens, API keys, card numbers and email addresses with `[Filtered]`. In the user of the event, an email address stays. The scrubber cannot find each secret, for example an argument with no name in a command line.
- An exception property can have a name, a phone number or a bank account, and the scrubber does not know these values. Set `MOTHTRAP_SEND_EXCEPTION_PROPERTIES=true` only if your exceptions have no such data.
- `scrub_allow` applies everywhere, also in the query and the body of a request. Never give it the name of a credential.

[Privacy defaults](https://github.com/amedina068/mothtrap-php#privacy-defaults) of `mothtrap-php` has the header list and the rules of the scrubber.

## Send a deploy

A deploy tells Mothtrap which commit is in an environment. The server must be v0.6.0 or later. Add the command to the deploy script, after `config:cache`:

```sh
php artisan mothtrap:deploy
```

| Option | Default |
|---|---|
| `--release` | `MOTHTRAP_RELEASE`, else the short SHA of `.git/HEAD` |
| `--environment` | `MOTHTRAP_ENVIRONMENT`, else `APP_ENV` |
| `--commit` | `MOTHTRAP_COMMIT`, else the full SHA of `.git/HEAD` |
| `--repository` | `MOTHTRAP_REPOSITORY`, else the `origin` URL of `.git/config` as `owner/name` |
| `--name` | none. A label for people, for example `forge #123`. |
| `--url` | none. The page of the deploy in the deploy tool. |
| `--strict` | off. Exits with code 1 also when the server does not answer or refuses the deploy. |

An outage of Mothtrap does not stop your deploy script: the command waits 2 seconds at most and exits with code 0. If `MOTHTRAP_ENABLED` is `false`, or the URL or the key is empty, the command prints one line and exits with code 0. Another setup problem, for example a key that is not valid, gives code 1.

[Deploys](https://github.com/amedina068/mothtrap-laravel/blob/main/docs/deploys.md) has the steps for Laravel Forge, Envoyer and GitHub Actions, and all the exit codes.

## When Mothtrap is down

The package sends after the response, after the job or at the end of the command. It sends each batch one time, and one send takes 2 seconds at most. After a failed or slow send, it sends nothing for 60 seconds (`outage_pause`). The events of this pause are lost, and your app continues.

An outage never makes a job fail or run two times. Without PHP-FPM, for example with `mod_php`, the user can wait for the send. [Sending](https://github.com/amedina068/mothtrap-laravel/blob/main/docs/sending.md) has the moment of each send, the log lines and the shared state.

## Troubleshooting

The package writes its problems to the PHP error log (`error_log` in `php.ini`) with the prefix `[mothtrap]`, and not to a Laravel log channel. After you change `.env`, run `php artisan config:clear`, or `config:cache` on a server.

| Output | Fix |
|---|---|
| Exceptions arrive, but no log line | Set `LOG_STACK=single,mothtrap` on that server, then run `php artisan config:cache`. |
| An event is missing | Set `MOTHTRAP_DEBUG=true`, then read the cause in the PHP error log. |
| `The user has no column and no accessor` | Correct the names in the key `user`. See [Identify the user](#identify-the-user). |
| Your tests make issues | See [Tests of your app](#tests-of-your-app). |
| `MOTHTRAP_URL or MOTHTRAP_KEY is empty` | Set both in `.env`. |
| `MOTHTRAP_ENABLED is false` | Set `MOTHTRAP_ENABLED=true`. |
| `The URL must start with https://` | Use `https://`, or an internal host. See [HTTP in Docker](#http-in-docker). |
| `The URL has user info` | Remove the user name and the password from `MOTHTRAP_URL`. |
| `missing_key`, `malformed_key` | Use the server key. It starts with `mts_`, or with `rbs_` if it is old. |
| `invalid_key` | The key is wrong or rotated. Rotate the key on the Keys page, then use the new key. |
| `key_disabled` | Enable the key on the Keys page, or use another key. |
| `unknown_version`, or a plain `404` | Correct `MOTHTRAP_URL`, or update a server older than v0.4.0. |
| `The server gave no answer in 2.00 seconds` | Make sure that this server can reach `MOTHTRAP_URL`. |
| `the server answered 302, a redirect` | Set `MOTHTRAP_URL` to the address that gives no redirect. |
| `the answer 200 is not from Mothtrap` | `MOTHTRAP_URL` is the address of another web server or of a login page. Correct it. |
| `the answer 403 has no Mothtrap error code` | Let the proxy or the firewall accept `POST` requests to `/api/ingest/v1/batch`. |
| `The app sends nothing until` | Read the cause in the next line. The app sends again after that time. |
| `The server is slow` | Look at the load of the Mothtrap server and at the network. |
| `Outage pause of 60 seconds` | Read the cause in the line, then run `php artisan mothtrap:test`. |
| `rate_limited` | Raise the limit of the key, or lower `MOTHTRAP_SAMPLE_RATE`. |
| `Mothtrap did not record this deploy` | Read the cause in the next line, then run `php artisan mothtrap:deploy` again. Your release is not affected. |
| `The deploy has no release` | Set `MOTHTRAP_RELEASE`, or give `--release`. |
| `The key is a browser key` | Use the server key (`mts_`). |
| `The deploy is not valid` | Correct the value. A commit has 7 to 40 hex characters. A repository is `owner/name`, not a URL. |
| `Deploys need Mothtrap server v0.6.0 or later` | Update the server, or remove the command from the deploy script. |

## Support

| SDK | `mothtrap-php` | PHP | Laravel | Protocol | Oldest Mothtrap server |
|---|---|---|---|---|---|
| 0.9 | 0.10 | 8.2 to 8.5 | 11, 12, 13 | 1.3 | v0.4.0. Deploys need v0.6.0. |
| 0.8 | 0.9 | 8.2 to 8.5 | 11, 12, 13 | 1.3 | v0.4.0. Deploys need v0.6.0. |
| 0.7 | 0.8 | 8.2 to 8.5 | 11, 12, 13 | 1.3 | v0.4.0. Deploys need v0.6.0. |
| 0.6 | 0.7 | 8.2 to 8.5 | 11, 12, 13 | 1.3 | v0.4.0. Deploys need v0.6.0. |
| 0.5 | 0.6 | 8.2 to 8.5 | 11, 12, 13 | 1.3 | v0.4.0. Deploys need v0.6.0. |
| 0.4 | 0.4 | 8.2 to 8.5 | 11, 12, 13 | 1.3 | v0.4.0. Deploys need v0.6.0. |
| 0.3 | 0.3 | 8.2 to 8.5 | 11, 12, 13 | 1.2 | v0.4.0. Deploys need v0.6.0. |
| 0.2 | 0.2 | 8.2 to 8.5 | 11, 12, 13 | 1.1 | v0.4.0 |
| 0.1 | 0.1 | 8.2 to 8.5 | 11, 12, 13 | 1.0 | v0.4.0 |

SDK 1.x keeps PHP 8.2 and Laravel 11. SDK 2.x drops them.

## More

- [Upgrade](https://github.com/amedina068/mothtrap-laravel/blob/main/docs/upgrade.md), also from `rustybar-laravel`
- [Changelog](https://github.com/amedina068/mothtrap-laravel/blob/main/CHANGELOG.md)
- [Development](https://github.com/amedina068/mothtrap-laravel/blob/main/docs/CONTRIBUTING.md) and [releases](https://github.com/amedina068/mothtrap-laravel/blob/main/docs/RELEASING.md)

## License

MIT. See [LICENSE](https://github.com/amedina068/mothtrap-laravel/blob/main/LICENSE).
