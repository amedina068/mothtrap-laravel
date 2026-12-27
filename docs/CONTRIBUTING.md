# Contributing

You need PHP 8.2 or later with Composer, Node 22.12 or later, and git.

```sh
git clone https://github.com/amedina068/mothtrap-laravel.git
cd mothtrap-laravel
composer install
scripts/fetch-protocol.sh
```

`scripts/fetch-protocol.sh` clones the [mothtrap-protocol](https://github.com/amedina068/mothtrap-protocol) tag of `.protocol-ref` into `.mothtrap-protocol/`. The tests use its JSON Schema and its reference server.

| Check | Command |
|---|---|
| Tests | `vendor/bin/phpunit` |
| Format | `vendor/bin/pint --test` |
| Static analysis | `vendor/bin/phpstan analyse` |
| Version and changelog | `php scripts/check-version.php` |
| Contract suite | `node .mothtrap-protocol/contract/runner/run.mjs --root .` |

The contract suite runs the `laravel-11`, `laravel-12` and `laravel-13` drivers of `contract/drivers/`. Each driver is a small Testbench app that installs this repo.

To test with another Laravel version:

```sh
composer require "laravel/framework:11.*" "orchestra/testbench:9.*" --dev --no-update
composer update
vendor/bin/phpunit
```

[RELEASING.md](RELEASING.md) has the release steps.
