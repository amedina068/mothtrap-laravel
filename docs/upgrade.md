# Upgrade

The [changelog](../CHANGELOG.md) has all the changes of each version. If you skip a version, do the steps of each version in order.

After each upgrade, run `php artisan config:cache`. Then restart the workers with `php artisan queue:restart`, `php artisan horizon:terminate` or `php artisan octane:reload`.

## From 0.8 to 0.9

1. Install the new version:

   ```sh
   composer require "mothtrap/mothtrap-laravel:^0.9" --with-dependencies
   ```

2. `code` and `key` with a usual value now go out. If one of these values must not leave your app, add its name to `scrub_fields` in `config/mothtrap.php`.
3. If a test of your app compares a filtered text, run it. A value in quotes now keeps its quotes, for example `--password='[Filtered]'`.
4. If your code calls `Scrubber` of `mothtrap-php`, read "Removed" in the [changelog of mothtrap-php](https://github.com/amedina068/mothtrap-php/blob/main/CHANGELOG.md).

## From 0.7 to 0.8

CAUTION: Look at `resolveUserUsing()` and at each `setUser()` before you update. The package now sends each field that they give, also the email, the names, the phone number and the IP address. Version 0.7 removed these fields or replaced them with `[Filtered]`, unless an option was on.

1. Remove the fields that must not leave the app from the callback of `resolveUserUsing()` and from the calls of `setUser()`.
2. Install the new version:

   ```sh
   composer require "mothtrap/mothtrap-laravel:^0.8" --with-dependencies
   ```

3. If your callback returns only attributes of the user, you can replace it with the key `user` of the log channel. Read [Identify the user](../README.md#identify-the-user).
4. The events of a web request now have the IP address of the visitor. If you do not want it, set `'send_user_ip' => false` in `config/mothtrap.php`.
5. Remove `MOTHTRAP_SEND_USER_IP`, `MOTHTRAP_SEND_USER_EMAIL` and `MOTHTRAP_SEND_USER_NAME` from `.env`, and also the names with `RUSTYBAR_`. The package does not read them now, so a variable that stays has no effect. To send the email and the names, use the key `user` of the log channel.
6. If you published `config/mothtrap.php`, copy the three `send_user_*` lines from the new file. Your old file still reads these variables, and it keeps the address out.
7. Look for log lines with a model, for example `Log::error('Failed', ['user' => $user])`. The event now has only the class name and the key. If you need an attribute, log this attribute.
8. If a deploy script needs an error when `MOTHTRAP_KEY` is empty, do this check in the script. `mothtrap:deploy` now exits with code 0.
9. If you have a daemon, look at each call of `Mothtrap::reset()`. It now also forgets the logged-in user. If the daemon has a service user, set it after each `reset()`, with `Auth::setUser($service)` or `Mothtrap::setUser(['id' => $service->id])`.
10. If a job or a message has the same user as an earlier one, log the user in again with `Auth::setUser()`. If the guard is not a session guard, give a new user object.
11. Run `php artisan mothtrap:test`. It shows the user fields that the events have.

## From 0.6 to 0.7

CAUTION: Look at `scrub` in `config/mothtrap.php`. Version 0.6 ignored `'scrub' => false`. Version 0.7 turns the scrubber off, and secrets leave the app. If you do not want this, delete the line.

1. Install the new version. This command does not update Laravel:

   ```sh
   composer require "mothtrap/mothtrap-laravel:^0.7" --with-dependencies
   ```

2. The event now has the result of `context()` of an exception and the visible data of the `Context` facade. If this data must not leave the app, set `MOTHTRAP_SEND_APP_CONTEXT=false`.
3. If your app adds fields to the user, for example `plan`, the event now has them. Read [Users and privacy](../README.md#identify-the-user).
4. Read the PHP error log. The package writes one line for each key of `config/mothtrap.php` that has a wrong value or no effect.

## From 0.5 to 0.6

1. Install the new version:

   ```sh
   composer require "mothtrap/mothtrap-laravel:^0.6" --with-dependencies
   ```

2. Expect some new issues one time. These errors can make a new issue: PHP warnings, errors in Blade views, exceptions of an anonymous class, log lines of `Log::error($exception)`, and fatal errors with PHP 8.5. Resolve the old issues.
3. If you have an alert or a filter for the update route of Livewire, for example `POST /livewire/update`, change it to `livewire <component>`.
4. If your app calls `init()` of `mothtrap-php` or makes a `Mothtrap\Client`, read the breaking changes of [mothtrap-php 0.7.0](https://github.com/amedina068/mothtrap-php/blob/main/CHANGELOG.md).

## From 0.4 to 0.5

1. Install the new version:

   ```sh
   composer require "mothtrap/mothtrap-laravel:^0.5" --with-dependencies
   ```

2. Look at `cache_store` in `config/mothtrap.php`. With no value, the state is now in private files, and not in the default cache store. If you set it, read [The shared state](sending.md#the-shared-state).
3. Look for log lines and scope data with a DTO, an API resource, a `Fluent` or a model with its own `toArray()`. The event now has only the class name. If you need the data, give the array, for example `$dto->toArray()`.
4. Remove `|| true` after `php artisan mothtrap:deploy`. If an outage of Mothtrap must stop your deploy script, add `--strict`.
5. If your app has its own `TransportInterface` or makes a `Mothtrap\Client`, read the breaking changes of [mothtrap-php 0.5.0 and 0.6.0](https://github.com/amedina068/mothtrap-php/blob/main/CHANGELOG.md).
6. Look at the exception handler of your app. If it does not call `parent::report()`, or implements only the `ExceptionHandler` contract, call `Mothtrap::captureException($e)` in `report()`.
7. Run `php artisan mothtrap:test`.

A job that calls `$this->fail()` and a job that reaches its timeout now make an event. So Mothtrap can show new issues.

## From rustybar-laravel 0.1

`mothtrap/mothtrap-laravel` is the new name of `rustybar/rustybar-laravel`. Your server key stays the same.

1. Replace the package:

   ```sh
   composer remove rustybar/rustybar-laravel rustybar/rustybar-php
   composer require mothtrap/mothtrap-laravel
   ```

2. Remove the `vcs` entries of the old packages from `composer.json`.
3. Change the namespace `Rustybar\` to `Mothtrap\`. The facade `Rustybar` is now `Mothtrap`.
4. In `config/logging.php`, change the channel driver `rustybar` to `mothtrap`.
5. Rename the variables `RUSTYBAR_*` to `MOTHTRAP_*`, for example `RUSTYBAR_URL` to `MOTHTRAP_URL`.
6. If the app has `config/rustybar.php`, rename it to `config/mothtrap.php`. Change `Rustybar\Release` in it to `Mothtrap\Release`.
7. Run `php artisan mothtrap:test`.

Until version 1.0.0, the package reads the old variables and the old `config/rustybar.php`, and logs one warning for each. With a cached config, the warning shows only for a variable of the process environment.
