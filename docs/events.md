# Events

[What the package sends](../README.md#what-the-package-sends) has the short list. This page has the data of each source.

## Exceptions

- An exception that Laravel reports has `handled: false`. An exception that your code gives to `report()` has `handled: true`.
- The level is the level of `$exceptions->level()`, else `error`.
- `extra.exception_context` has the result of `context()` of the exception and of `buildContextUsing()`. `contexts.laravel` has the visible data of the `Context` facade. If the event is too large, the package removes this data first.
- With `send_app_context`, `context()` and `buildContextUsing()` run two times for each report. If this code is slow or changes data, set `MOTHTRAP_SEND_APP_CONTEXT=false`.
- `contexts.framework` has the Laravel version, the route name, the route template and the controller action.
- An exception in `register()` of a service provider also makes an event.

If your exception handler does not call `parent::report()`, the package gets no event of a failed scheduled task. In your `report()`, call `Mothtrap::captureException($e)`.

## SQL

A `QueryException` gives `contexts.database` with the connection and the SQL. Each value in the SQL becomes `?`. If the package cannot read the SQL with certainty, the event has only the connection.

The event has the message of the exception without its SQL and its bindings. The same rule applies to log lines, contexts, tags and breadcrumbs with a copy of this text. The message of the driver stays, and the scrubber filters the values in it.

## Blade frames

A frame of a Blade view has the path and the line of the Blade file. If the package does not know the exact line, the frame has no line. This occurs for a component tag on several lines, for the same expression two times in a file, and for some directives of your app.

## Livewire

An error in a Livewire component gives `contexts.livewire` and the transaction `livewire <component>`, when the request has only one component.

## Queue jobs

`contexts.job` has the name, the id, the queue, the connection, the attempts and the maximum of tries. Each job has its own scope, so the data of one job does not go into the next job.

If your code catches the exception of `dispatchSync()`, only the event of that exception has the data of the job.

## Commands

A failed command has `contexts.command`. A failed scheduled task has `contexts.schedule`. The value of an option with a sensitive name becomes `[Filtered]`, for example `--password=x`. The scrubber does not find a secret in an argument with no name, or in a short option such as `-px`.

If a person types a wrong command or a wrong option in a terminal, the package makes no event. The same error in a cron job or in a deploy script makes an event.

## Log lines with an exception

- Under the key `exception`, the log line makes an exception event. Its own text is in `extra.log_message`.
- Under another key, the event is a log event with the frames of that exception.
- `Log::error($exception)` makes a log event with the frames of the exception. The messages of the previous exceptions are in `extra.previous`.
- If a text only looks like an exception, the event has no frames, and the lines of the stack are in `extra.stack` without the arguments.

To always get the full exception, use `report($exception)`.

## Objects

In a log line, in `context()` of an exception and in the `Context` facade, a model gives only its class name and its key. In `setExtra()` and `setContext()`, a model gives its attributes.

[Event data](https://github.com/amedina068/mothtrap-php/blob/main/docs/event-data.md) of `mothtrap-php` has the result for models, collections, DTOs and other objects.
