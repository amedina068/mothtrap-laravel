# Changelog

All notable changes to `mothtrap/mothtrap-laravel` (formerly `rustybar/rustybar-laravel`) are in this file. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). The package uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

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
