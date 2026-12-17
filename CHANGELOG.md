# Changelog

All notable changes to `rustybar/rustybar-laravel` are in this file. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). The package uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Changed

- Tests: the contract suite uses the `rustybar-protocol` tag `protocol-v1.0.6` (`.protocol-ref`). Before, it used `protocol-v1.0.3`. The SDK code does not change.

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
