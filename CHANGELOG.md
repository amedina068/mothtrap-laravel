# Changelog

All notable changes to `rustybar/rustybar-laravel` are in this file. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). The package uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.0] - not released

### Added

- The service provider with auto-discovery, the `Rustybar` facade and `config/rustybar.php`.
- Exception reports through the `reportable` callback of the Laravel exception handler.
- The `rustybar` log channel. A logged exception that the handler already sent makes no second event.
- The user from `Auth::user()` with the privacy options, and `Rustybar::resolveUserUsing()`.
- The request data, the route template as the transaction and `contexts.framework`.
- The release from `RUSTYBAR_RELEASE` or `.git/HEAD`.
- `php artisan rustybar:test`.
