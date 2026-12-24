# mothtrap-laravel

Mothtrap (formerly rustybar) is a self-hosted error tracker. This package is the Laravel SDK of [Mothtrap](https://mothtrap.amedina.me). It is on [Packagist](https://packagist.org/packages/mothtrap/mothtrap-laravel). It sends exceptions, log records, failed queue jobs and failed commands with the Mothtrap ingest protocol v1. It uses [`mothtrap/mothtrap-php`](https://packagist.org/packages/mothtrap/mothtrap-php).

## Support

| SDK | `mothtrap-php` | Protocol | Oldest server | PHP | Laravel |
|---|---|---|---|---|---|
| 0.7.x | 0.8.x | 1.3 | v0.4.0 for events, v0.6.0 for deploys | 8.2 to 8.5 | 11, 12, 13 |
| 0.6.x | 0.7.x | 1.3 | v0.4.0 for events, v0.6.0 for deploys | 8.2 to 8.5 | 11, 12, 13 |
| 0.5.x | 0.6.x | 1.3 | v0.4.0 for events, v0.6.0 for deploys | 8.2 to 8.5 | 11, 12, 13 |
| 0.4.x | 0.4.x | 1.3 | v0.4.0 for events, v0.6.0 for deploys | 8.2 to 8.5 | 11, 12, 13 |
| 0.3.x | 0.3.x | 1.2 | v0.4.0 for events, v0.6.0 for deploys | 8.2 to 8.5 | 11, 12, 13 |
| 0.2.x | 0.2.x | 1.1 | v0.4.0 | 8.2 to 8.5 | 11, 12, 13 |
| 0.1.x | 0.1.x | 1.0 | v0.4.0 | 8.2 to 8.5 | 11, 12, 13 |

Protocol 1.3 sends the links between exceptions as a tree. Mothtrap server v0.9.0 and later shows the source of each link. An older server reads the list as a chain, as before.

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

4. Add the log channel to `channels` in `config/logging.php`:

   ```php
   'mothtrap' => [
       'driver' => 'mothtrap',
       'level' => 'warning',
   ],
   ```

   Then add the channel to the stack in the environment of the app. The `stack` channel of a new Laravel app reads this variable:

   ```dotenv
   LOG_CHANNEL=stack
   LOG_STACK=single,mothtrap
   ```

   If the `stack` channel of your app has a fixed list, add `'mothtrap'` to that list. Keep your other channels, for example `single` or `daily`.

   The file `.env` is not in git. So set `LOG_STACK` on each server too, where the other variables of the app are. Then run `php artisan config:cache` there. Without this step, the server sends exceptions, but no log line.

5. Send a test exception and a test message:

   ```sh
   php artisan mothtrap:test
   ```

   The command prints the status and the time of the answer, the event ids and a link to the issues. It warns when the answer takes more than 1 second. The command ignores an [outage pause](#when-mothtrap-is-down), so it always sends. If the app is in a pause, or if a refused key turned it off, the command prints the cause and the end time. It does not end the pause. It exits with code 1 in these cases:

   - The server does not answer or refuses the test. The command prints the error code and the fix.
   - The answer does not come from Mothtrap, for example it is a redirect or the page of a proxy. The command prints the cause and the fix.
   - `MOTHTRAP_ENABLED` is `false`. The command sends nothing.

   The command prints the URL without a user name or a password.

   Run the command as the user of PHP-FPM. Another user has its own [send state](#the-send-state), so the command cannot see the pause of the web app.

6. The command does not use the log channel. To test the channel, write one log line on each server:

   ```sh
   php artisan tinker --execute 'Log::warning("The log channel works on ".gethostname());'
   ```

   The line must be in the issues of the project. If it is not there, look at `LOG_STACK` on that server, then run `php artisan config:cache`.

7. Stop the events of your tests. If `.env` has the URL and the key, `php artisan test` sends events too. See [Tests of your app](#tests-of-your-app).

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

The command sends one `deploy` item and prints the result:

```text
Mothtrap accepted the deploy of shop@2.4.0 to production, commit a1b2c3d of acme/shop.
The server answered 202 in 0.05 seconds.
```

| Option | Default |
|---|---|
| `--release` | The configured release: `MOTHTRAP_RELEASE`, else the short SHA of `.git/HEAD`. |
| `--environment` | The configured environment: `MOTHTRAP_ENVIRONMENT`, else `APP_ENV`. |
| `--commit` | `MOTHTRAP_COMMIT`, else the full SHA of `.git/HEAD`. A branch ref comes from its file, else from `.git/packed-refs`. |
| `--repository` | `MOTHTRAP_REPOSITORY`, else the `origin` URL of `.git/config` as `owner/name`. Both `git@github.com:acme/shop.git` and `https://github.com/acme/shop.git` give `acme/shop`. |
| `--name` | None. A label for people, for example `forge #123`. |
| `--url` | None. The page of the deploy in the deploy tool. |
| `--strict` | Off. Exits with code 1 also when the server does not answer or refuses the deploy. |

The command reads the git files and runs no shell command. If the app has no `.git` folder and no `MOTHTRAP_COMMIT`, the deploy has no commit. The command then still sends the deploy and succeeds.

A Mothtrap server that is down does not stop your deploy script. The command waits 2 seconds at most and sends the deploy one time. It ignores an outage pause.

When Mothtrap does not record the deploy, the release of your app is not affected. The command prints the cause:

```text
Mothtrap did not record this deploy. The release of your app is not affected.
Cause: The deploy did not reach the server: Failed to connect to errors.example.com port 443.
The server gave no answer in 0.01 seconds.
To send this deploy again, run the same command: php artisan mothtrap:deploy.
The exit code is 0, so the deploy script continues. Use --strict to stop it.
```

| Case | Exit code | With `--strict` |
|---|---|---|
| The server accepts the deploy. | 0 | 0 |
| The server does not answer, or it refuses the deploy. The command prints the cause. | 0 | 1 |
| `MOTHTRAP_URL` or `MOTHTRAP_KEY` is empty or not valid, or `MOTHTRAP_ENABLED` is `false`. | 1 | 1 |
| The key is a browser key (`mtp_` or `rbp_`). Only a server key can send a deploy. | 1 | 1 |
| A value is not valid, for example `--commit=HEAD` or `--repository=https://github.com/acme/shop`. | 1 | 1 |

In the last three cases, the command sends no request, and a person must correct the setup. A server older than v0.6.0 answers `unsupported_item_type`, and the command says that deploys need v0.6.0 or later.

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
| Queue jobs | A job that throws, a job that calls `$this->fail()`, and a job that reaches its timeout. The event has `contexts.job` (name, id, queue, connection, attempts, max tries) and the job class as the transaction. Each job has its own scope, so the data of one job does not go into the next job. If your code catches the exception of `dispatchSync()`, only the event of that exception has the data of the job. If you put it into a new exception, that event has the data of your code. The later events have the breadcrumbs of the job. |
| Console commands | A failed command has `contexts.command` and the command name as the transaction. The exception of a failed scheduled task has `contexts.schedule`. Laravel applies `dontReport` and the throttle rules to it too. |
| HTTP requests | `transaction` is the method and the route template, for example `POST /checkout/{order}`. `contexts.framework` has the Laravel version, the route name, the route template and the controller action. |

An exception or a log line in `register()` of a service provider also makes an event. The package keeps it until the app starts, and does not load the config or the user earlier. If the app cannot start, the package sends it at the end of the process.

A `QueryException` gives `contexts.database`: the name of the connection and the SQL. Each value in the SQL becomes `?`, and the comments go away. If the package cannot read the SQL with certainty, for example with a `\'` in a text or with an unknown database driver, the event has only the connection. In SQLite, a name in double quotes can be a text, so the package keeps only the names of the tables. An error in a Livewire component gives `contexts.livewire` and the transaction `livewire <component>`, when the request has only one component.

A frame of a compiled Blade view has the path and the line of the Blade file. If the package does not know the exact line, the frame has no line, and its source shows the compiled line with a note. This occurs for a component tag on several lines, for the same expression two times in a file, and for some directives of your app.

If a person types a wrong command or a wrong option of `artisan` in a terminal, the package makes no event. The same error in a cron job or a deploy script makes an event.

If a log line has an exception in its context, under any key, the event has the frames of that exception. Only the key `exception` makes an exception event. `Log::error($exception)` gives a log event with the frames of the exception, and with no paths in its title. The messages of the previous exceptions are in `extra.previous`. A person can write a text that looks like an exception, for example in a form that your app logs. So the package reads the source of a file only if PHP already runs this file. A file in the config folder is never valid, because it can have a secret. In other cases, the event has no frames, and the lines of the stack are in `extra.stack` without the arguments. If the text has SQL, the title is the one of the database error, because a value in the SQL can look like the next exception. `report($exception)` has no such limit.

The event has the data that your app gives to its own log. `extra.exception_context` has the result of `context()` of the exception and of `buildContextUsing()`. `contexts.laravel` has the visible data of the `Context` facade, also in a queue job. The package never reads the hidden data of `Context`. The scrubber applies to all this data. If the event is too large, the package removes this data first. To send none of it, set `MOTHTRAP_SEND_APP_CONTEXT=false`.

With `send_app_context`, `context()` and `buildContextUsing()` run two times for each report: one time for the event, and one time for the log of Laravel. If this code is slow or changes data, set `MOTHTRAP_SEND_APP_CONTEXT=false`.

If your code calls `report($exception)`, the event says that the exception is handled. If a log line has an exception and its own text, the text is in `extra.log_message`.

One error makes one event. When the exception handler sends an exception, and Laravel also logs it to the `mothtrap` channel, the channel skips it.

The message of a `QueryException` has the SQL with the bindings. The package sends the message without the part that starts at ` (Connection: ` or ` (SQL: `. The same rule applies to each other exception, log record, context, tag and breadcrumb that has a copy of this text, for example a `DeadlockException` or an exception object in a log context. The message of the driver stays, and the scrubber filters the values in it, for example an email address.

If a text has a stack of PHP, for example from `getTraceAsString()`, the package removes the arguments of the calls.

A command line can have a secret, for example in the exception of a failed scheduled task. The scrubber of `mothtrap-php` replaces the value of each option with a sensitive name with `[Filtered]`, for example `--password=x` and `--token x`. The words of `scrub_fields` apply too. The scrubber cannot find a secret in an argument with no name, or in a short option such as `-px`.

A log line runs no query. The SDK reads the attributes of a model and the items of a collection or a paginator. It runs no accessor, no cast and no relation, and it does not read a `LazyCollection`. An attribute with an accessor, a cast class or an `encrypted` cast gives `[Accessor]`, `[Cast]` or `[Encrypted]`, because its database value can be private.

An API resource, and a DTO with the interface `JsonSerializable`, `Arrayable` or `Jsonable`, give only the class name. A model or a collection with its own `toArray()`, `getHidden()` or a similar method also gives only the class name, because only your code knows which data is private. If the event needs the data of a DTO, give the array to the log:

```php
use Illuminate\Support\Facades\Log;

Log::warning('Order refused', ['order' => $dto->toArray()]);
```

The section [Objects in the data](https://github.com/amedina068/mothtrap-php#objects-in-the-data) of the README of `mothtrap-php` has all the types.

Under Octane, each request, task and tick starts with `Client::reset()`: the base scope, with no data and no pushed scope.

In your own daemon, or in the message handlers of Laravel Reverb, call `Mothtrap::reset()` at the start of each message. Without it, an event can have the data of an earlier message. Call `Mothtrap::flush()` after the message. Without it, the events wait in the buffer, because the package has no timer:

```php
use Mothtrap\Laravel\Facades\Mothtrap;

while ($message = $consumer->next()) {
    Mothtrap::reset();
    $handler->handle($message);
    Mothtrap::flush();
}
```

A `SIGTERM` with no handler stops PHP immediately, and the events in the buffer are lost. If your daemon runs for a long time, handle the signal with `$this->trap()` and end the loop.

## Choose what to report

First, Laravel applies the rules of your app: `dontReport`, `ShouldntReport` and `throttle()`. Then the package reads these keys of `config/mothtrap.php`, in the order of the table. They apply to exceptions, log lines, jobs and your own captures.

| Key | Variable | Default | Effect |
|---|---|---|---|
| `enabled` | `MOTHTRAP_ENABLED` | `true` | `false` turns off all sends. |
| `min_level` | `MOTHTRAP_MIN_LEVEL` | none | The lowest level that goes out: `debug`, `info`, `warning`, `error`, `critical` or `fatal`. It only removes events. The `level` of the log channel applies first, and `debug` writes no line for a record below it. An exception has the level of `$exceptions->level()`, or else `error`. |
| `ignore_exceptions` | | `[]` | Class names. The subclasses count too. |
| `ignore_loggers` | | `[]` | Names of log channels, as in `config/logging.php`. A `stack` channel needs a `name` (see below). |
| `ignore_transactions` | | `[]` | Routes, commands, job classes and components, for example `GET /up` and `livewire counter`. |
| `ignore_messages` | | `[]` | Parts of the message. |
| `sample_rate` | `MOTHTRAP_SAMPLE_RATE` | `1.0` | The share of the events that go out. |
| `before_send` | | `null` | An invokable class or a `[class, method]` pair. It gets the event and the exception, and returns the event, or `null` to drop it. |
| `debug` | `MOTHTRAP_DEBUG` | `false` | Writes one line in the PHP error log for each event that does not go out, with the cause. |

The [mothtrap-php README](https://github.com/amedina068/mothtrap-php#choose-what-to-report) has the rules for the patterns. `*` stands for any characters in a name, and `/^timeout/i` is a regular expression.

Ignore a health check, an admin job and a message:

```php
'ignore_transactions' => ['GET /up', 'App\Jobs\Admin\*'],
'ignore_messages' => ['Connection reset by peer'],
```

A `stack` channel does not tell its key to the package. Give it a name in `config/logging.php`, and then use `'ignore_loggers' => ['payments']`:

```php
'payments' => [
    'driver' => 'stack',
    'name' => 'payments',
    'channels' => ['daily', 'mothtrap'],
],
```

If a stack has no `name`, Laravel uses the name of the environment, for example `production`. If `ignore_loggers` has the key of such a stack, the package logs one line.

Find out why an event is missing:

```dotenv
MOTHTRAP_DEBUG=true
```

Decide with your own class:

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

## When the package sends

The package never sends while your code runs under a time limit or while a user waits for the response.

| Place | The moment of the send |
|---|---|
| A web request | After the response, in the `terminate` phase. After `exit()`, `dd()` or a fatal error, PHP-FPM also gives the response to the user first. With another web server, for example Apache with `mod_php`, the user can wait for the send. |
| `queue:work`, `horizon:work` | After the job, before the worker takes the next job. The queue removed the job, and the job timeout does not run. |
| `queue:work --once`, `queue:listen` | At the end of the process that ran the job. |
| A job that reaches its timeout | When the worker stops the process. This costs 2 seconds at most. |
| The `sync` queue | After the request or the command that started the job. |
| A command | At the end of the command. |
| `Artisan::call()` in a web request | After the response. |
| Octane | After the response, before the worker takes the next request. The events of a task go with the next tick, or after the task when `octane.tick` is `false`. |

A send uses the thread of PHP. Thus the worker is busy for the time of the send, 2 seconds at most. With a healthy server, this is some milliseconds.

The option `mode` (`MOTHTRAP_MODE`) sets the automatic send:

| Mode | Effect |
|---|---|
| `auto` | The default. `worker` in the console, and `request` in a web server. |
| `request` | Sends only at the moments of the table above. |
| `worker` | Also sends when 50 events, 1 MiB or 5 seconds of events wait. The package turns this off during a queue job and during an Octane request. Do not use it with PHP-FPM, because a user can then wait for the send. |

The package has no timer. If your own command runs forever, and not through `queue:work`, call `Mothtrap::flush()` when it is idle. If not, its last events wait in the buffer.

A slow send can add 2 seconds between two jobs. If you set `retry_after` in `config/queue.php`, make it some seconds longer than the longest job timeout, as the Laravel documentation says. The package does not change this rule: the queue removes the job before the send.

## When Mothtrap is down

A Mothtrap server that is down or slow does not stop your app:

- The package sends each batch one time. It never retries.
- One send takes 2 seconds at most, for all its batches together.
- After a failed send, or a send of more than 1 second, an **outage pause** of 60 seconds starts (`outage_pause`). During the pause, the package opens no connection and drops the new events.
- After the pause, one process sends one request. If it fails, the next pause starts.
- An outage never makes a job fail, stops a worker or makes a job run two times.

The events of an outage are lost. The PHP error log has one line for the start of the pause:

```text
[mothtrap] Outage pause of 60 seconds for errors.example.com: network error, Operation timed out after 1999 milliseconds with 0 bytes received. This send lost 1 event. Until the end of the pause, the SDK sends nothing and drops the events.
```

A worker or a command also writes one line at its first dropped event, one line when the server is back, and one line at its end with the number of dropped events. These lines go to the PHP error log (`error_log` in `php.ini`), and not to a Laravel log channel, because such a channel can send to Mothtrap. Under PHP-FPM, the next request writes the line of an earlier request.

The [mothtrap-php README](https://github.com/amedina068/mothtrap-php#when-mothtrap-is-down) has the full list of answers and log lines, and the limits for a DNS server that does not answer.

## Users and privacy

By default, the event has only `user.id`. The package reads the user that your app already loaded. It never makes a query for the user, and it does not start a session or an auth guard that the request did not use. If the app did not load the user, `user.id` is the id in the session.

For an Eloquent user, the package reads only the attributes that the query loaded. Thus it works with `Model::shouldBeStrict()`.

| Variable | Default | Effect |
|---|---|---|
| `MOTHTRAP_SEND_USER_EMAIL` | `false` | Sends `user.email`. |
| `MOTHTRAP_SEND_USER_NAME` | `false` | Sends `user.name` and `user.username`. |
| `MOTHTRAP_SEND_USER_IP` | `false` | Sends `user.ip_address` from `$request->ip()`, so the trusted proxies of the app apply. |

The package does not send the public properties of an exception. A property can hold a name, a phone number or a bank account, and the scrubber does not know these values. If your exceptions have no such data, set `MOTHTRAP_SEND_EXCEPTION_PROPERTIES=true`. Then the text, the numbers and the booleans in the public properties go out in `contexts.exception`, for example `$orderId`.

To choose the user fields yourself, give a resolver in a service provider:

```php
use Mothtrap\Laravel\Facades\Mothtrap;

Mothtrap::resolveUserUsing(fn ($user) => [
    'id' => $user->getAuthIdentifier(),
    'email' => $user->email,
]);
```

The options above still decide if the email, the name and the IP address leave the app, also for a field such as `first_name` or `last_login_ip`. A phone number, an address and a birth date become `[Filtered]`, unless `scrub_allow` has the name of the field. Each other field, for example `plan`, goes to `user.data`. When the app did not load the user, the package does not call the resolver, and the event has no user.

The request data has only the header allow list (`Accept`, `Accept-Language`, `Content-Type`, `Content-Length`, `Host`, `Origin`, `Referer`, `User-Agent`, `X-Request-Id`, `X-Forwarded-For`), the query and no body. `X-Forwarded-For` needs `MOTHTRAP_SEND_USER_IP`. The scrubber removes the value of each sensitive key, such as `password`, `token` and `session`. It also removes secret values in free text, such as email addresses and tokens in exception and log messages. The "Privacy defaults" section of the [mothtrap-php README](https://github.com/amedina068/mothtrap-php#privacy-defaults) lists the rules.

## Breadcrumbs

| Key in `breadcrumbs` | Default | Breadcrumb |
|---|---|---|
| `logs` | on | Each log record. |
| `cache` | on | Cache hit, missed, written and forgotten, with the key. The package removes an IP address, a session id and a hash from the key. |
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
| `environment` | `MOTHTRAP_ENVIRONMENT` | `APP_ENV` |
| `release` | `MOTHTRAP_RELEASE` | The commit of `.git/HEAD`, read as a file |
| `server_name` | `MOTHTRAP_SERVER_NAME` | The host name of the server. `false` sends no name. |
| `dist` | | `null`, the build of the release |
| `tags` | | `[]`, tags for all events, for example `['region' => 'mx']`. A tag of the scope with the same name wins. |
| `send_app_context` | `MOTHTRAP_SEND_APP_CONTEXT` | `true` (see [What the package sends](#what-the-package-sends)) |
| `attach_stacktrace` | `MOTHTRAP_ATTACH_STACKTRACE` | `false`. If it is `true`, each log line has the stack of its log call. |
| `send_user_email`, `send_user_name`, `send_user_ip` | see above | `false` |
| `send_exception_properties` | `MOTHTRAP_SEND_EXCEPTION_PROPERTIES` | `false` (see [Users and privacy](#users-and-privacy)) |
| `request_body` | `MOTHTRAP_REQUEST_BODY` | `never` (`small` is 10 KiB or less, `always` is 64 KiB or less) |
| `request_headers` | | `[]`, more header names to send |
| `scrub_fields` | | `[]`, more key words to remove |
| `scrub_allow` | | `[]`, exact key names that the scrubber keeps, for example `cookie_consent`. A name applies everywhere, also in the query and the body of a request, so never give the name of a credential. |
| `scrub` | | `true`. `false` turns off the scrubber. |
| `context_lines` | | `5` source lines before and after the line of a frame |
| `include_frame_vars` | | `false`. `true` sends the arguments of each call. |
| `in_app_include`, `in_app_exclude` | | `[]`, path prefixes relative to `base_path()` |
| `max_breadcrumbs` | | `50` |
| `before_breadcrumb` | | `null`, an invokable class or a `[class, method]` pair |
| `mode` | `MOTHTRAP_MODE` | `auto` (see [When the package sends](#when-the-package-sends)) |
| `timeout`, `connect_timeout` | | `2.0` and `1.0` seconds. These values are also the maximum. |
| `outage_pause` | | `60` seconds |
| `compress` | | `true`, gzip |
| `max_buffer_items`, `max_buffer_bytes` | | `500` events and 5 MiB. A full buffer drops the new events. |
| `cache_store` | `MOTHTRAP_CACHE_STORE` | none: private files (see [The send state](#the-send-state)) |

The section [Choose what to report](#choose-what-to-report) has the other keys. `config/mothtrap.php` also accepts each other option of [mothtrap-php](https://github.com/amedina068/mothtrap-php#options), except the options for error handlers and for the request, because Laravel does that work. If your file has no new key, the key has its default. If a key has no effect, the package logs one line with its name.

The SDK sends nothing when `url` or `key` is empty. A setup problem goes to the PHP error log with the prefix `[mothtrap]`, one time for each command and one time in an hour for the web requests.

If the value of another key is not valid, the default of that key applies, and the log gets one line. `before_send` and `scrub_fields` protect your data, so a value that is not valid turns the SDK off.

### The release

Set the release in the deploy script, before `config:cache`:

```sh
export MOTHTRAP_RELEASE="$(git rev-parse --short HEAD)"
php artisan config:cache
```

Without this variable, the SDK reads the commit from `.git/HEAD`. The config cache keeps the value until the next `config:cache`.

### The send state

The state is the outage pause, the rate limits of a `429` answer, and the turn-off of 10 minutes after a refused key. All PHP processes of one server share it, so one process finds an outage and the others do not wait.

By default, the state is in private files, in the folder `mothtrap-<user id>` of the temporary folder of the system. The files have no event and no key. Each server and each container has its own state. If the files have a fault, each process keeps the state in its memory.

To share the state between several servers, set `cache_store` (`MOTHTRAP_CACHE_STORE`) to the name of a store in `config/cache.php`, for example `redis`. The cache keys are `mothtrap.<hash>.<name>`. The hash is the SHA-1 of the URL and the key, so two apps on one Redis do not share the state.

**Before you set `cache_store`:** PHP cannot stop a cache call that hangs. A Redis server that does not answer can cost 60 seconds with the default settings of Laravel. Use a store with a short `timeout` and `read_timeout`. The package calls the store only when it captures or sends an event. A request, a job or a command with no event makes no call.

To end a pause by hand, remove the folder and run `php artisan queue:restart`.

### HTTP in Docker

The SDK sends the server key in each request, so it needs `https://` for a public host. An app in Docker often reaches Mothtrap by an internal name with no TLS. For example, the Compose service `mothtrap`:

```dotenv
MOTHTRAP_URL=http://mothtrap:8080
```

The SDK accepts `http://` for these internal hosts:

- `localhost`, and a name that ends in `.localhost`, `.test`, `.internal` or `.local`, for example `host.docker.internal`.
- A name with no dot, for example a Docker Compose service name.
- A loopback or private IPv4 address: `127.0.0.0/8`, `10.0.0.0/8`, `172.16.0.0/12` and `192.168.0.0/16`.
- The IPv6 loopback `::1`, or a unique local IPv6 address (`fc00::/7`).

Link-local addresses (`169.254.0.0/16`, `fe80::/10`) need `https://`, because cloud metadata services use them. The SDK reads the host from the URL text only. It does no DNS lookup. The section "HTTPS and internal hosts" of the [mothtrap-php README](https://github.com/amedina068/mothtrap-php#https-and-internal-hosts) gives all the rules.

## Tests of your app

If `.env` has the URL and the key, your tests send real events. For example, a test that expects a response 500 makes an issue. Choose one of these two ways. Do not use both, because the second one needs the package to be on.

**Send nothing.** Set the variable in `phpunit.xml`:

```xml
<env name="MOTHTRAP_ENABLED" value="false"/>
```

**Read the events in a test.** The package makes its client when the app starts. So bind the `MemoryTransport` in `register()` of a service provider, and not in the test:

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

Then read the events in the test. The package sends nothing to a server:

```php
use Mothtrap\Laravel\Facades\Mothtrap;
use Mothtrap\Transport\TransportInterface;

$this->get('/broken')->assertStatus(500);

Mothtrap::flush();
$events = $this->app->make(TransportInterface::class)->events();
$this->assertSame('RuntimeException', $events[0]['exceptions'][0]['type']);
```

## Upgrade from 0.6

1. Look at `scrub` in `config/mothtrap.php`. Version 0.6 ignored `'scrub' => false`. Now it turns the scrubber off, and secrets leave the app. If you do not want this, delete the line.
2. Install the new version. It also updates `mothtrap/mothtrap-php` to 0.8. It does not update Laravel:

   ```sh
   composer require "mothtrap/mothtrap-laravel:^0.7" --with-dependencies
   ```

3. The event now has the result of `context()` of an exception and the visible data of the `Context` facade. If this data must not leave the app, set `MOTHTRAP_SEND_APP_CONTEXT=false`.
4. If your app adds fields to the user, for example `plan`, the event now has them. Read the rules in [Users and privacy](#users-and-privacy).
5. Run `php artisan config:cache`, then restart the workers.
6. Read the PHP error log. The package writes one line for each key of `config/mothtrap.php` that has a wrong value or no effect.

## Upgrade from 0.5

1. Install the new version. It also updates `mothtrap/mothtrap-php` to 0.7. It does not update Laravel:

   ```sh
   composer require "mothtrap/mothtrap-laravel:^0.6" --with-dependencies
   ```

2. Expect some new issues one time. PHP warnings and errors in Blade views make a new issue, because their first frame is now correct. Exceptions of an anonymous class, log lines of `Log::error($exception)`, and fatal errors with PHP 8.5 can do the same. The old issues get no more events, so resolve them.
3. If you have an alert or a filter for the transaction of the update route of Livewire, for example `POST /livewire/update`, change it to `livewire <component>`.
4. If your app calls `init()` of `mothtrap-php` or makes a `Mothtrap\Client` itself, read the breaking changes of [mothtrap-php 0.7.0](https://github.com/amedina068/mothtrap-php/blob/main/CHANGELOG.md).
5. Run `php artisan config:cache`, then restart the workers.

## Upgrade from 0.4

1. Install the new version. It also updates `mothtrap/mothtrap-php`. It does not update Laravel:

   ```sh
   composer require "mothtrap/mothtrap-laravel:^0.5" --with-dependencies
   ```

2. If your app has `config/mothtrap.php`, add the new keys `outage_pause`, `max_buffer_items` and `max_buffer_bytes`. Without them, the package uses the defaults.
3. In the same file, look at `cache_store`. With no value, the state is now in private files, and not in the default cache store. If you set `MOTHTRAP_CACHE_STORE`, read [The send state](#the-send-state).
4. Look for log lines and `setContext()` or `setExtra()` calls with a DTO, an API resource, a `Fluent` or a model with its own `toArray()`. The event now has only the class name of these objects. If you need the data, give the array, for example `$dto->toArray()`.
5. Remove `|| true` after `php artisan mothtrap:deploy`. If an outage of Mothtrap must stop your deploy script, add `--strict`.
6. If your app has its own `TransportInterface`, or makes a `Mothtrap\Client` itself, read the breaking changes of [mothtrap-php 0.5.0 and 0.6.0](https://github.com/amedina068/mothtrap-php/blob/main/CHANGELOG.md).
7. Look at the exception handler of your app. If it does not call `parent::report()`, or implements only the `ExceptionHandler` contract, the package gets no event of a failed scheduled task. In `report()`, send the exception with `Mothtrap::captureException($e)`, or log it: `Log::channel('mothtrap')->error($e->getMessage(), ['exception' => $e])`.
8. Run `php artisan config:cache`, then restart the workers: `php artisan queue:restart`, `php artisan horizon:terminate` or `php artisan octane:reload`.
9. Run `php artisan mothtrap:test`.

A job that calls `$this->fail()` and a job that reaches its timeout now make an event. So Mothtrap can show issues that it did not show before.

## Upgrade from rustybar-laravel 0.1

Version 0.2.0 renames the package. Protocol 1.1 changes only the names. The server key and the behavior stay the same.

1. Replace the package:

   ```sh
   composer remove rustybar/rustybar-laravel rustybar/rustybar-php
   composer require mothtrap/mothtrap-laravel
   ```

   Remove the `vcs` entries of the old packages from `composer.json`.

2. Change the namespace `Rustybar\` to `Mothtrap\` in the code of the app. The facade `Rustybar` is now `Mothtrap`.
3. In `config/logging.php`, change the channel driver `rustybar` to `mothtrap`. Laravel does not know the driver `rustybar` any more.
4. Rename the environment variables `RUSTYBAR_*` to `MOTHTRAP_*`, for example `RUSTYBAR_URL` to `MOTHTRAP_URL`.
5. If the app has `config/rustybar.php`, rename it to `config/mothtrap.php`, and change `Rustybar\Release` in it to `Mothtrap\Release`. As an alternative, delete it and run `php artisan vendor:publish --tag=mothtrap-config`.
6. The test command is now `php artisan mothtrap:test`. Run it.

Until version 1.0.0, the package keeps these fallbacks. Each one logs one warning when the app starts:

- `config/mothtrap.php` reads an old `RUSTYBAR_*` name when the `MOTHTRAP_*` name is not set. With a cached config, Laravel does not read `.env`, so the warning shows only for a variable of the process environment.
- When the app has `config/rustybar.php` and no `config/mothtrap.php`, the package reads the old file. The class `Rustybar\Release` stays, so the old file loads.

A server key that starts with `rbs_` stays valid. A new or rotated key starts with `mts_`.

## Troubleshooting

| Output | Fix |
|---|---|
| Exceptions arrive, but no log line | Set `LOG_STACK=single,mothtrap` on that server, then run `php artisan config:cache`. See step 6 of [Install](#install). |
| An event is missing | Set `MOTHTRAP_DEBUG=true`, then read the cause in the PHP error log. |
| Your tests make issues | See [Tests of your app](#tests-of-your-app). |
| `MOTHTRAP_URL or MOTHTRAP_KEY is empty` | Set both in `.env`, then run `php artisan config:clear`. |
| `MOTHTRAP_ENABLED is false` | Set `MOTHTRAP_ENABLED=true`, then run `php artisan config:clear`. |
| `The URL must start with https://` | Use `https://` in `MOTHTRAP_URL`, or an internal host (see [HTTP in Docker](#http-in-docker)). |
| `The URL has user info` | Remove the user name and the password from `MOTHTRAP_URL`. |
| `missing_key`, `malformed_key` | Use the server key. It starts with `mts_`, or with `rbs_` for a key from before the rename. |
| `invalid_key` | Copy the current server key from the Keys page. |
| `key_disabled` | Turn the key on, or use another key. |
| `unknown_version`, or a plain `404` | The server is older than v0.4.0, or `MOTHTRAP_URL` is wrong. |
| `The server gave no answer in 2.00 seconds` | Make sure that this server can reach `MOTHTRAP_URL`. |
| `the server answered 302, a redirect` | Set `MOTHTRAP_URL` to the address that gives no redirect. |
| `the answer 200 is not from Mothtrap` | `MOTHTRAP_URL` is the address of another web server or of a login page. Correct it. |
| `the answer 403 has no Mothtrap error code` | A proxy or a firewall stops the request. Let it accept `POST` requests to `/api/ingest/v1/batch`. |
| `The app sends nothing until` | The app is in an outage pause, or a refused key turned it off. Read the cause in the next line. The app sends again after the time in the line. |
| `Mothtrap did not record this deploy` | Read the cause in the next line, then run `php artisan mothtrap:deploy` again. The release of your app is not affected. |
| `The server is slow` | Look at the load of the Mothtrap server and at the network. A send of more than 1 second starts an outage pause. |
| `Outage pause of 60 seconds` (in the PHP error log) | Read the cause in the line, then run `php artisan mothtrap:test`. See [When Mothtrap is down](#when-mothtrap-is-down). |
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
composer update
vendor/bin/phpunit
```

[`docs/RELEASING.md`](docs/RELEASING.md) describes the release to Packagist.

## License

MIT. See [LICENSE](LICENSE).
