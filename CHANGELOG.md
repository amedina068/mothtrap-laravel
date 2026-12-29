# Changelog

All notable changes to `mothtrap/mothtrap-laravel` (formerly `rustybar/rustybar-laravel`) are in this file. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). The package uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.9.0] - 2026-12-28

In short:

- The scrubber finds more secrets, for example the URL of a webhook and a private key with no END line.
- In the data that your app writes, `code` and `key` with a usual value now stay visible, for example `code: "E1234"`. Version 0.8 filtered all of them. A random value with small letters, capitals and digits is still `[Filtered]`, and also a hash of 32 or more characters.
- A large event keeps its small values, for example the id of an order. A long text becomes `[Truncated]` when the event has more than about 200,000 characters.

### Changed

- The package requires `mothtrap/mothtrap-php` `^0.10.0`. Its scrubber has the rules of the Mothtrap server. Some methods of `Scrubber` are gone. Its [CHANGELOG](https://github.com/amedina068/mothtrap-php/blob/main/CHANGELOG.md) has all the changes.
- A filtered option in the command line of a scheduled task keeps its quotes, for example `--password='[Filtered]'`.
- If the `context()` of an exception, the `Context` facade or the user has very much text, the texts after the limit become `[Truncated]`. The small values stay. Before, the SDK could remove all the data of a large part.

## [0.8.0] - 2026-12-24

### Changed

- **Look at `resolveUserUsing()` and at each `setUser()` before you update.** Your app now decides which user fields go out. The package sends each field that you give, for example the email, the username and the phone number. Before, the email, the names and the IP address disappeared with no notice, unless an option was on. A phone number, an address and a birth date became `[Filtered]`.
- The events of a web request have the IP address of the visitor, from `$request->ip()`, also when nobody is logged in. An `ip_address` that your app gives stays. `'send_user_ip' => false` in `config/mothtrap.php` turns the address off.
- The variables `MOTHTRAP_SEND_USER_IP`, `MOTHTRAP_SEND_USER_EMAIL` and `MOTHTRAP_SEND_USER_NAME`, and the same names with `RUSTYBAR_`, have no effect. The keys in `config/mothtrap.php` stay. `send_user_email` and `send_user_name` act only when your app chooses no user fields.
- `send_user_ip` does not send the header `X-Forwarded-For`. An app that needs it adds it to `request_headers`.
- If the callback of `resolveUserUsing()` returns `null`, the event has no user, and also no IP address. If the callback throws or returns a wrong type, the event has the id and the IP address. Before, the event had no user.
- The id of the user is always a string.
- An Eloquent model in a log line, in the `context()` of an exception, in the `Context` facade or in the breadcrumb of a log line gives only its class name and its key. Before, it gave its attributes, for example the name of a person.
- `mothtrap:deploy` exits with code 0 and prints one line when `MOTHTRAP_ENABLED` is `false`, or when the URL or the key is empty. Before, it exited with code 1, and a deploy script stopped.
- The package requires `mothtrap/mothtrap-php` `^0.9.0`. Its CHANGELOG has the other changes.

### Added

- The key `user` of the `mothtrap` channel in `config/logging.php`, for example `'user' => ['id', 'username']`. The list chooses the user fields of all the events, with no code. The same key is in `config/mothtrap.php`. The README section "Identify the user" describes it.
- `Mothtrap::setUser()` in the facade. An object, for example a model, gives only its id.
- `Mothtrap::currentUser()` returns the user fields of the events, for example to give them to the browser SDK.
- `mothtrap:test` prints the user fields that the events have, and the names in the list that the user model does not have.

### Fixed

- `mothtrap:test` works directly after you make a key. The server knows a new key only after some seconds, so the command tries again for 8 seconds.
- The user that a queue job logs in is no longer in the events of the next job of the worker. Before, this occurred when a job called `Auth::login()` or `Auth::setUser()`.
- The user, the tags and the breadcrumbs of a closure in the schedule are no longer in the events of the next task of the same `schedule:run`.
- In a console process, `Mothtrap::reset()` also forgets the logged-in user. So an event of a daemon does not have the user of an earlier message. An event has the user again after the app logs the user in again. In a web request, `reset()` keeps the logged-in user.
- The user that `Context::hydrated()` logs in for a queue job is no longer in the events of the next job.
- An event of an Octane task or tick no longer has the data of a request.

## [0.7.0] - 2026-12-24

### Changed

- **Look at `scrub` in `config/mothtrap.php` before you update.** `'scrub' => false` had no effect before. Now it turns the scrubber off, and secrets leave the app.
- These keys of `config/mothtrap.php` also had no effect before, and now they have one: `scrub_allow`, `include_frame_vars`, `context_lines`, `before_breadcrumb`, `dist`, `compress`, and each other option of `mothtrap-php` that applies in Laravel.
- If a value in `config/mothtrap.php` is not valid, the default of that key applies, and the PHP error log gets one line. Before, a wrong `mode` or `timeout` turned the SDK off. A wrong `url`, `key`, `before_send` or `scrub_fields` still turns it off.
- The package requires `mothtrap/mothtrap-php` `^0.8.0`. Its CHANGELOG has the other changes.
- The scrubber keeps `author`, `author_id`, `token_count`, `session_minutes`, `boarding_pass`, `country[code]`, `error[code]`, `sort[key]` and similar names. Before, their values were `[Filtered]`. To filter a name again, add it to `scrub_fields`.
- `contexts.exception` has the code of an exception, when it is not 0, and the SQLSTATE of a database error.
- An event has `extra.exception_context`: the result of `context()` of the exception and of `buildContextUsing()`. It has `contexts.laravel`: the visible data of the `Context` facade, also in a queue job. The scrubber applies to both. `send_app_context` (`MOTHTRAP_SEND_APP_CONTEXT`) turns them off. With it, `context()` runs two times for each report: one time for the event, and one time for the log of Laravel.
- An exception that your code gives to `report()` has `handled: true`. Before, it had `handled: false`.
- An exception has the level that your app set with `$exceptions->level()`. Before, the level was always `error`.
- A log line with an exception has its own text in `extra.log_message`.
- An unknown field of the user, for example `plan`, goes to `user.data`. Before, it disappeared. The names of a person need `send_user_name`, and an IP address needs `send_user_ip`. A phone number, an address and a birth date become `[Filtered]`, unless `scrub_allow` has the name. The key rules of the scrubber apply to these fields also with `'scrub' => false`.
- A stack in a text, for example from `getTraceAsString()`, has no arguments of the calls. If your app logs such a text as the message, and `zend.exception_ignore_args` is off, Mothtrap makes a new issue one time.

### Added

- The configuration keys `min_level` (`MOTHTRAP_MIN_LEVEL`), `ignore_messages`, `ignore_transactions`, `ignore_loggers` and `debug` (`MOTHTRAP_DEBUG`). The README section "Choose what to report" describes them.
- The configuration keys `tags`, `scrub_allow`, `scrub`, `before_breadcrumb`, `context_lines`, `include_frame_vars`, `dist` and `compress`.
- The package logs one line with the keys of `config/mothtrap.php` that have no effect, for example a key with a typing error.

### Fixed

- Under Octane, the log channel lost all its events when the first request of a worker wrote no log line. The events of the exception handler arrived.
- A text in a log line that looks like an exception cannot select a line of a config file. Before, this was possible in an app with no config cache.
- In SQLite, `contexts.database` has no value after `is distinct from` with a comment between the words.

## [0.6.0] - 2026-12-24

### Changed

- The package requires `mothtrap/mothtrap-php` `^0.7.0`. Its CHANGELOG has the other changes, for example more secret values that the scrubber removes.
- Mothtrap makes new issues one time after the upgrade. The old issues get no more events, so resolve them. This applies to these errors:
  - PHP warnings, because the first frame is now the place of the warning, and not the error handler of Laravel.
  - Errors in Blade views, because the frame has the Blade file.
  - Exceptions of an anonymous class, and log lines of `Log::error($exception)`, because they have no path now.
  - Fatal errors with PHP 8.5, because they have their stack.
- A frame of a compiled Blade view has the path and the line of the Blade file. Before, it had the path of the compiled file. If the package does not know the exact line, the frame has no line, and its source shows the compiled line.
- An event with a `QueryException` has `contexts.database`: the connection and the SQL. Each value in the SQL becomes `?`, and the comments go away. If the package cannot read the SQL with certainty, it sends only the connection. In SQLite, a text in double quotes also becomes `?`, except the name of a table.
- An error in a Livewire request with one component has the transaction `livewire <component>` and `contexts.livewire`. Before, all the components had the transaction of the update route.
- If a person types a wrong command or a wrong option of `artisan` in a terminal, the package makes no event.
- The constructor of `MothtrapLogHandler` accepts a closure that gives the client, and has a fifth argument. A call with the arguments of 0.5.0 works as before.

### Added

- The configuration key `send_exception_properties` (`MOTHTRAP_SEND_EXCEPTION_PROPERTIES`), off by default. It sends the public properties of an exception in `contexts.exception`.
- The configuration keys `server_name` (`MOTHTRAP_SERVER_NAME`, `false` sends no name) and `attach_stacktrace` (`MOTHTRAP_ATTACH_STACKTRACE`).
- A log line with an exception under any key of its context has the frames of that exception.
- With PHP 8.5, a fatal error has the frames of its stack. PHP gives no stack when the memory limit stops the script.

### Fixed

- An exception in `register()` of a service provider makes an event, and a log line there arrives. Before, both were lost, and the log line wrote an error of the log driver.
- An anonymous class in the type of an exception does not show the path of its file.
- `Log::error($exception)` has the frames of the exception. Its title has no path and no stack. The messages of the previous exceptions are in `extra.previous`. The package reads no file that only the text names.
- The breadcrumb of a log line with the text of an exception has no stack and no arguments.
- The PHP error log says "The SDK failed to start" for an error that is not in the configuration.
- The README uses port 8080 for Mothtrap in Docker, and adds the log channel with `LOG_STACK`. It also says how a daemon sends its events.

## [0.5.0] - 2026-12-23

A Mothtrap server that is down or slow does not stop the app, a queue worker or a deploy. The package uses `mothtrap/mothtrap-php` 0.6, which obeys the outage rules of the protocol tag `protocol-v1.3.2`. The README section "When Mothtrap is down" describes them, and "Upgrade from 0.4" gives the steps. This release has breaking changes. It speaks protocol 1.3, as 0.4.0.

### Breaking changes

- The package requires `mothtrap/mothtrap-php` `^0.6.0`. Its CHANGELOG lists the breaking changes of 0.5.0 and 0.6.0. The package never retries, one send takes 2 seconds at most, and a failed or slow send starts an outage pause of 60 seconds that drops the events.
- An object with the interface `JsonSerializable`, `Arrayable` or `Jsonable` in a log context, in `extra` or in a context becomes its class name, for example a DTO, an API resource or a `Fluent`. If the event needs the data, give the array, for example `$dto->toArray()`. Models, collections, paginators and UUID objects still give their data, but no accessor, no cast and no relation. An attribute with an accessor, a cast class or an `encrypted` cast gives a marker, for example `[Accessor]`. A model or a collection that hides data with its own code, for example its own `toArray()`, becomes its class name.
- With no `cache_store`, the package keeps its state in private files, and not in the default cache store. Before, a Redis server that did not answer added 60 seconds to a request with an event. To share the state between several servers, set `MOTHTRAP_CACHE_STORE`.
- `mothtrap:deploy` exits with code 0 when the server does not answer or refuses the deploy. It still exits with code 1 for a setup that a person must correct. The new option `--strict` gives code 1 in all these cases.
- A job that calls `$this->fail()`, and a job that reaches its timeout, now make an event. Before, the package did not see them.
- The package never loads the user. Before, it could make a query while it handled an error. When the app did not load the user, the event has only the id of the session, and the package does not call the resolver of `resolveUserUsing()`.
- `EventContext::withoutSql()` is removed. The constructors of the classes in `Mothtrap\Laravel\Integrations` have new arguments.

### Added

- The configuration keys `outage_pause`, `max_buffer_items` and `max_buffer_bytes`.
- `mothtrap:test` and `mothtrap:deploy` print the time of the answer, and warn when it is more than 1 second.
- `mothtrap:test` prints a warning when the app is in an outage pause or when a refused key turned it off. The warning has the cause and the end time.

### Fixed

- The package sends after a queue job, never inside it. The queue removed the job, and the job timeout does not run. Before, a job with 120 warnings and a slow server reached its timeout, the worker stopped, and the job failed.
- Under Octane, the package sends after the response. Before, each 50 events made the user wait.
- After `exit()` or `dd()` under PHP-FPM, the user gets the response before the package sends.
- `mothtrap:test` ignores an outage pause and an earlier refusal of the key.
- An error in an event listener of the package goes to the PHP error log. Before, it could make a job fail.
- The package works with `Model::shouldBeStrict()`. It reads only the attributes that the query loaded.
- The breadcrumb of a cache key has no session id, no IP address and no hash.
- The package removes the SQL from each exception message, log record, context, tag and breadcrumb, also when the text is in an object. Before, it did so only for a `QueryException`.
- A log line runs no query and throws nothing. Before, a log context with models ran their accessors and relations, also in a healthy request and for a line that no channel keeps. The channel also formatted the full context, with no limit. With `Model::shouldBeStrict()`, that threw an exception into the app, also with `MOTHTRAP_ENABLED=false`.
- With `MOTHTRAP_ENABLED=false`, the package does not read the release or make the `before_send` class, and the log channel reads no context.
- A number as a cache key, for example `Cache::get(5)`, makes a breadcrumb. Before, the app got a `TypeError`. A queue connection with no name works too.
- After the app catches the exception of `dispatchSync()`, its next events do not have the user, the tags, the contexts and the transaction of the job. Only the event of that exception object has them. The breadcrumbs of the job go to the code that called it.
- The rules `dontReport`, `ShouldntReport` and `throttle()` apply to the exception of a scheduled task. Before, the package sent each one.
- The package gets the exception of a scheduled task from the exception handler of Laravel. If your app has its own handler that does not call `parent::report()`, or that implements only the contract, the package gets no exception. The handler must then send the exception itself, or log it to the `mothtrap` channel. Before, the package sent a failed scheduled task also with such a handler.
- If a queue job calls `Mothtrap::reset()`, the data that it sets later does not go into the next job of the worker.
- If your code puts the exception of a sync job into a new exception, the event has the data of your code, for example the name and the id of the worker job. The exception chain shows the exception of the sync job. Before, the event had the data of the sync job.
- The scrubber removes the values of sensitive options from a command line, for example `--password=x` and `--token x`. Before, a failed scheduled task sent them in the exception message, in the transaction and in `contexts.schedule`.
- `mothtrap:test` and `mothtrap:deploy` print the cause and the fix for an answer that does not come from Mothtrap, for example a redirect or the page of a proxy. Before, they printed only the status.
- `mothtrap:deploy` says that the release of the app is not affected when Mothtrap does not record the deploy. Before, it said "The deploy failed".
- A log context with a text under the key `exception` keeps the text.
- A command that another command calls does not send before the first command ends. A command that a web request calls with `Artisan::call()` does not send before the response.
- A setup problem makes one line in an hour in the PHP error log of a web server. Before, each request wrote it.
- The README gives an example with `MemoryTransport` that works. Before, the example had no effect, because the package makes its client before the test starts.

### Changed

- Tests: the contract suite and the schema tests use the `mothtrap-protocol` tag `protocol-v1.3.2`. The drivers `laravel-11`, `laravel-12` and `laravel-13` have the capabilities `app_path`, `outage_pause` and `shared_pause`, and pass 37 scenarios each. Before, they passed 22.
- The branch alias of `main` is `0.5.x-dev`.

## [0.4.0] - 2026-12-22

### Changed

- Composer gets `mothtrap/mothtrap-php` from Packagist. `composer.json` and the drivers in `contract/drivers/laravel-*` no longer have the `vcs` entry for its GitHub repo. The branch alias of `main` is `0.4.x-dev`.
- Tests: the contract suite and the schema tests use the `mothtrap-protocol` tag `protocol-v1.3.0` (`.protocol-ref`). Before, they used `protocol-v1.2.0`. The drivers `laravel-11`, `laravel-12` and `laravel-13` keep the results of their 21 scenarios, also `console_command`.
- The package requires `mothtrap/mothtrap-php` `^0.4.0`. Before, it required `^0.3.0`. The drivers in `contract/drivers/laravel-*` have the same constraint, and their `composer.lock` files have `v0.4.0`.
- The SDK speaks protocol 1.3 through `mothtrap-php`. It sends the header `Mothtrap-Protocol: 1.3`. The caught exception has `mechanism.exception_id` 0. Each `getPrevious()` exception has the mechanism `type` `chained`, the `source` `previous`, its position as `exception_id` and the position of its parent as `parent_id`.
- A server of protocol 1.2 or older drops the new mechanism fields and reads the list as a chain, as before. The events keep working with Mothtrap server v0.4.0 and later.
- Tests: the drivers `laravel-11`, `laravel-12` and `laravel-13` declare the capability `exception_source`. They run one more scenario, `exception_chain_source` of `protocol-v1.3.0`, and pass 22 scenarios each.

- Docs: the README section "Move from rollbar-laravel" no longer says that the server keeps each rollbar-laravel issue. Mothtrap server v0.9.0 removed the bridge that joined these issues, so the same error makes a new issue after the move. The section no longer tells you to keep rollbar-laravel for one week.

## [0.3.0] - 2026-12-18

This release adds `php artisan mothtrap:deploy` (protocol 1.2). A deploy needs Mothtrap server v0.6.0 or later. The events do not change, so the SDK keeps working with server v0.4.0 and later.

### Added

- `php artisan mothtrap:deploy` sends a `deploy` item of protocol 1.2 and prints a one-line result. The options are `--environment`, `--release`, `--commit`, `--repository`, `--name` and `--url`. The command reads the commit from `MOTHTRAP_COMMIT`, else from `.git/HEAD` (with `packed-refs`), and the repository from `MOTHTRAP_REPOSITORY`, else from the `origin` URL. It runs no shell command. The README section "Send a deploy" gives the steps for Forge, Envoyer and GitHub Actions.
- The command exits with code 1 when the server refuses the deploy, when `MOTHTRAP_URL` or `MOTHTRAP_KEY` is empty, for a browser key, and for a value that is not valid. With no `.git` folder and no `MOTHTRAP_COMMIT`, it sends the deploy with no commit and exits with code 0.

### Changed

- The package requires `mothtrap/mothtrap-php` `^0.3.0`, because `mothtrap:deploy` needs its new `Deploy` class. The drivers in `contract/drivers/laravel-*` have the same constraint. The `vcs` entry for `https://github.com/amedina068/mothtrap-php` stays until Packagist has the package.
- Tests: the contract suite and the schema tests use the `mothtrap-protocol` tag `protocol-v1.2.0` (`.protocol-ref`). Before, they used `protocol-v1.1.1`. The deploy tests validate each batch against the schema of the tag, and the copy `tests/Fixtures/deploy-1.2.schema.json` is removed.
- The branch alias of `main` is `0.3.x-dev`.
- The SDK speaks protocol 1.2 through `mothtrap-php`. It sends the header `Mothtrap-Protocol: 1.2`.

## [0.2.0] - 2026-12-17

rustybar is now Mothtrap. This release renames the package. The options and the behavior stay the same. The README section "Upgrade from rustybar-laravel 0.1" gives the steps.

### Changed

- The package is `mothtrap/mothtrap-laravel`. Before, it was `rustybar/rustybar-laravel`. The repo is `amedina068/mothtrap-laravel`.
- The package requires `mothtrap/mothtrap-php` `^0.2.0`. The `vcs` entry in `composer.json` points to `https://github.com/amedina068/mothtrap-php`. That version speaks protocol 1.1: it sends `Mothtrap-Protocol: 1.1`, and it reads `Mothtrap-Rate-Limits`, else `Rustybar-Rate-Limits`.
- The namespace is `Mothtrap\Laravel\`. Before, it was `Rustybar\Laravel\`.
- The service provider is `Mothtrap\Laravel\MothtrapServiceProvider`. The facade is `Mothtrap`. The manager is `MothtrapManager`, and the log handler is `MothtrapLogHandler`.
- The config file is `config/mothtrap.php`, and the config key is `mothtrap`. The publish tag is `mothtrap-config`.
- The log channel driver is `mothtrap`. The test command is `php artisan mothtrap:test`.
- The environment variables are `MOTHTRAP_*`, for example `MOTHTRAP_URL` and `MOTHTRAP_KEY`.
- The SDK name in each batch is `mothtrap.php.laravel`. The package in `sdk.packages` is `composer:mothtrap/mothtrap-laravel`.
- The key names in the cache start with `mothtrap.`.
- Tests: the contract suite uses the `mothtrap-protocol` tag `protocol-v1.1.1` (`.protocol-ref`), with the new scenario `protocol_header`. Before, it used `protocol-v1.0.3`. The test keys have the new prefixes `mts_` and `mtp_`.

### Deprecated

- The old environment variables `RUSTYBAR_*`. `config/mothtrap.php` reads an old name when the new name is not set. The package logs one warning with the old names when the app starts. Version 1.0.0 removes them.
- The old config file `config/rustybar.php`. When the app has no `config/mothtrap.php`, the package reads the old file and logs one warning when the app starts. The class `Rustybar\Release` stays, so that the old file loads. Version 1.0.0 removes both.

## [0.1.0] - 2026-12-17

### Added

- The service provider with auto-discovery, the `Rustybar` facade and `config/rustybar.php`.
- Exception reports through the `reportable` callback of the Laravel exception handler.
- The `rustybar` log channel. A record below the level of the channel becomes a breadcrumb. A logged exception that the handler already sent makes no second event.
- A scope for each queue job, with `contexts.job` and the job class as the transaction.
- `contexts.command` for console commands, and events for failed scheduled tasks.
- The user from `Auth::user()` with the privacy options, and `Rustybar::resolveUserUsing()`.
- The request data, the route template as the transaction and `contexts.framework`.
- Breadcrumbs for logs, cache, the HTTP client, routes, queue jobs and commands. SQL queries and their bindings are off by default.
- The release from `RUSTYBAR_RELEASE` or `.git/HEAD`.
- The send state in the Laravel cache, so all workers stop after a `429` or a refused key.
- The scope reset for each Octane request.
- `php artisan rustybar:test`.

### Changed

- The package requires `rustybar/rustybar-php` `^0.1.2`. That version accepts `http://` for internal hosts, for example a Docker Compose service name, `*.internal` and private IP addresses. The README section "HTTP in Docker" lists the hosts.

### Security

- The message of a `QueryException` is sent without the SQL and the bindings (audit P1).
- `rustybar:test` does not run when `RUSTYBAR_ENABLED` is `false`, and prints the URL without user info (audit P14).
- An Octane request calls `Client::reset()`, so a pushed scope of an earlier request goes away (audit P17).
- The package requires `rustybar/rustybar-php` `^0.1.1`. That version scrubs secret values in messages, hides the key, refuses unsafe URLs, keeps a copy of the breadcrumb data, stops a capture inside `before_send` or the log channel, caps `Retry-After` and puts a hash of the URL and the key in the cache key names (audit P1 to P13).
