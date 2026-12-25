<?php

declare(strict_types=1);

// The configuration of mothtrap-laravel. README.md describes each key.
//
// Each MOTHTRAP_* variable has the old name RUSTYBAR_* as a fallback until
// version 1.0.0.

return [

    // The base URL of the Mothtrap server and the server key of the project.
    // The SDK sends nothing when one of them is empty.
    'url' => env('MOTHTRAP_URL', env('RUSTYBAR_URL')),
    'key' => env('MOTHTRAP_KEY', env('RUSTYBAR_KEY')),

    // false turns off all sends, for example in tests.
    'enabled' => env('MOTHTRAP_ENABLED', env('RUSTYBAR_ENABLED', true)),

    'environment' => env('MOTHTRAP_ENVIRONMENT', env('RUSTYBAR_ENVIRONMENT', env('APP_ENV', 'production'))),

    // MOTHTRAP_RELEASE, else the commit of .git/HEAD. The config cache keeps
    // the value, so run config:cache after the deploy.
    'release' => env('MOTHTRAP_RELEASE', env('RUSTYBAR_RELEASE', static fn(): ?string => Mothtrap\Release::fromGit(base_path()))),

    // The name of this server in the events. null is the host name. false
    // sends no name.
    'server_name' => env('MOTHTRAP_SERVER_NAME'),

    // The version of a build of the release, for example the number of the build.
    'dist' => null,

    // Tags for all events, for example ['region' => 'mx'].
    'tags' => [],

    'sample_rate' => (float) env('MOTHTRAP_SAMPLE_RATE', env('RUSTYBAR_SAMPLE_RATE', 1.0)),

    // The fields of the logged-in user that go out, for example
    // ['id', 'username' => 'nickname', 'plan']. The key 'user' of the mothtrap
    // channel in config/logging.php is the usual place, and it wins. With null,
    // only the id goes out.
    'user' => null,

    // Personal data that the SDK finds itself. These options act only when your
    // app gives no user: no key 'user', no setUser() and no resolveUserUsing().
    // send_user_ip also adds the IP address of the request to your user.
    'send_user_email' => (bool) env('MOTHTRAP_SEND_USER_EMAIL', env('RUSTYBAR_SEND_USER_EMAIL', false)),
    'send_user_name' => (bool) env('MOTHTRAP_SEND_USER_NAME', env('RUSTYBAR_SEND_USER_NAME', false)),
    'send_user_ip' => (bool) env('MOTHTRAP_SEND_USER_IP', env('RUSTYBAR_SEND_USER_IP', false)),

    // true sends the text, the numbers and the booleans in the public
    // properties of each exception, for example $orderId. A property can also
    // hold a name, a phone number or a bank account, and the scrubber does not
    // know these values. Turn it on only if your exceptions have no such data.
    'send_exception_properties' => (bool) env('MOTHTRAP_SEND_EXCEPTION_PROPERTIES', false),

    // true sends the data that the app gives to its own log: the context() of
    // an exception, buildContextUsing() and the visible data of the Context
    // facade.
    'send_app_context' => (bool) env('MOTHTRAP_SEND_APP_CONTEXT', true),

    // never, small (10 KiB or less) or always (64 KiB or less).
    'request_body' => env('MOTHTRAP_REQUEST_BODY', env('RUSTYBAR_REQUEST_BODY', 'never')),

    // More request headers to send, in addition to the default allow list.
    'request_headers' => [],

    // More key words for the scrubber, in addition to the default words.
    'scrub_fields' => [],

    // Key names that the scrubber keeps, for example 'cookie_consent'. A name
    // applies everywhere, also in the query and the body of a request, so never
    // give the name of a credential. The rules for the values still apply.
    'scrub_allow' => [],

    // false turns off the scrubber, and then the server is the only filter.
    'scrub' => true,

    // The lowest level that goes out: debug, info, warning, error, critical or
    // fatal. null sends all levels. It only removes events: the level of the log
    // channel applies first, and debug writes no line for a record below it.
    'min_level' => env('MOTHTRAP_MIN_LEVEL'),

    // Exception classes that the SDK does not send. The dontReport list of
    // the app applies first.
    'ignore_exceptions' => [],

    // The SDK ignores an event when its message contains one of these texts, or
    // when its transaction or its log channel is equal to one of them. "*"
    // stands for any characters in a transaction and in a channel. A text such
    // as '/^timeout/i' is a regular expression.
    //
    // A stack in config/logging.php needs a name, for example
    // 'payments' => ['driver' => 'stack', 'name' => 'payments', ...]. With no
    // name, its log lines have the name of the environment.
    'ignore_messages' => [],
    'ignore_transactions' => [],
    'ignore_loggers' => [],

    // true writes one line in the PHP error log for each event that does not go
    // out, with the cause.
    'debug' => (bool) env('MOTHTRAP_DEBUG', false),

    // Path prefixes, relative to base_path(). With no rule, the server
    // decides which frames are in the app.
    'in_app_include' => [],
    'in_app_exclude' => [],

    // true adds the call stack to the event of a log line. It shows the place
    // of the log call, and it costs some time for each event.
    'attach_stacktrace' => (bool) env('MOTHTRAP_ATTACH_STACKTRACE', false),

    // The source lines before and after the line of a frame, from 0 to 5.
    'context_lines' => 5,

    // true sends the arguments of each call. They can have personal data.
    'include_frame_vars' => false,

    'max_breadcrumbs' => 50,

    'breadcrumbs' => [
        'logs' => true,
        'cache' => true,
        'http_client' => true,
        'queue' => true,
        'commands' => true,
        'routes' => true,
        'queries' => false,
        'query_bindings' => false,
    ],

    // A class name or a [class, method] pair. The method gets the event and
    // the exception, and returns the event or null to drop it.
    'before_send' => null,

    // The same for a breadcrumb. The method gets the breadcrumb, and returns it
    // or null to drop it.
    'before_breadcrumb' => null,

    // auto, request or worker. request sends only after the response. worker
    // also sends when 50 events, 1 MiB or 5 seconds of events wait, but never
    // inside a queue job. auto is worker in the console and request in a web
    // server.
    'mode' => env('MOTHTRAP_MODE', env('RUSTYBAR_MODE', 'auto')),

    // The time limits of one send, in seconds. 2.0 and 1.0 are the maximum.
    'timeout' => 2.0,
    'connect_timeout' => 1.0,

    // true sends the events with gzip.
    'compress' => true,

    // After a failed or slow send, the SDK sends nothing for this number of
    // seconds and drops the events. So an outage of Mothtrap costs the app
    // one short wait for each pause.
    'outage_pause' => 60,

    // When the buffer of the process is full, the SDK drops the new events.
    'max_buffer_items' => 500,
    'max_buffer_bytes' => 5 * 1024 * 1024,

    // The place of the outage pause, the turn-off state and the rate limits.
    // null is a private folder in the temporary folder of the server. The
    // name of a cache store shares them between several servers. Then a cache
    // that hangs makes the app wait, so use a short timeout for that store.
    'cache_store' => env('MOTHTRAP_CACHE_STORE', env('RUSTYBAR_CACHE_STORE')),

];
