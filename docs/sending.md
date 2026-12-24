# Sending

## The moment of the send

| Place | The moment |
|---|---|
| A web request | After the response. With PHP-FPM, this also applies after `exit()`, `dd()` or a fatal error. With another web server, for example `mod_php`, the user can wait. |
| `queue:work`, `horizon:work` | After the job, before the worker takes the next job. |
| `queue:work --once`, `queue:listen` | At the end of the process that ran the job. |
| A job that reaches its timeout | When the worker stops the process. |
| The `sync` queue | After the request or the command that started the job. |
| A command | At the end of the command. |
| `Artisan::call()` in a web request | After the response. |
| Octane | After the response. The events of a task go with the next tick, or after the task when `octane.tick` is `false`. |

The PHP process is busy during the send, for 2 seconds at most. So a slow send can add 2 seconds between two jobs. If you set `retry_after` in `config/queue.php`, make it some seconds longer than the longest job timeout.

## The mode

| `MOTHTRAP_MODE` | Effect |
|---|---|
| `auto` | `worker` in the console, and `request` in a web server. |
| `request` | Sends only at the moments of the table above. |
| `worker` | Also sends when 50 events, 1 MiB or 5 seconds of events wait. This is off during a queue job and during an Octane request. |

Do not use `worker` with PHP-FPM, because a user can then wait for the send.

## Log lines

A pause writes one line to the PHP error log when it starts:

```text
[mothtrap] Outage pause of 60 seconds for errors.example.com: network error, Operation timed out after 1999 milliseconds with 0 bytes received. This send lost 1 event. Until the end of the pause, the SDK sends nothing and drops the events.
```

A worker or a command also writes one line at its first dropped event, and one line when the server is back. At its end, it writes the number of dropped events. Under PHP-FPM, the next request writes the line of an earlier request.

[Sending](https://github.com/amedina068/mothtrap-php/blob/main/docs/sending.md) of `mothtrap-php` has the action for each answer of the server, and the DNS settings.

## The shared state

The state is the outage pause, the rate limits of a `429` answer, and the turn-off of 10 minutes after a refused key. All PHP processes of one user on one server share it.

By default, the state is in the folder `mothtrap-<user id>` of the temporary folder. The files have no event and no key. Each server and each container has its own state.

To share the state between servers, set `MOTHTRAP_CACHE_STORE` to the name of a store in `config/cache.php`, for example `redis`. Two apps on one store do not share the state.

CAUTION: Use a store with a short `timeout` and `read_timeout`. PHP cannot stop a cache call that hangs. With the default settings of Laravel, a Redis server that does not answer can cost 60 seconds.

To end a pause by hand, remove the folder and run `php artisan queue:restart`.
