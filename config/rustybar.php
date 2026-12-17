<?php

declare(strict_types=1);

// The configuration of rustybar-laravel. README.md describes each key.

return [

    // The base URL of the rustybar server and the server key of the project.
    // The SDK sends nothing when one of them is empty.
    'url' => env('RUSTYBAR_URL'),
    'key' => env('RUSTYBAR_KEY'),

    // false turns off all sends, for example in tests.
    'enabled' => env('RUSTYBAR_ENABLED', true),

    'environment' => env('RUSTYBAR_ENVIRONMENT', env('APP_ENV', 'production')),

    // RUSTYBAR_RELEASE, else the commit of .git/HEAD. The config cache keeps
    // the value, so run config:cache after the deploy.
    'release' => env('RUSTYBAR_RELEASE', static fn(): ?string => Rustybar\Release::fromGit(base_path())),

    'sample_rate' => (float) env('RUSTYBAR_SAMPLE_RATE', 1.0),

    // Personal data. The SDK sends only user.id unless you turn these on.
    'send_user_email' => (bool) env('RUSTYBAR_SEND_USER_EMAIL', false),
    'send_user_name' => (bool) env('RUSTYBAR_SEND_USER_NAME', false),
    'send_user_ip' => (bool) env('RUSTYBAR_SEND_USER_IP', false),

    // never, small (10 KiB or less) or always (64 KiB or less).
    'request_body' => env('RUSTYBAR_REQUEST_BODY', 'never'),

    // More request headers to send, in addition to the default allow list.
    'request_headers' => [],

    // More key words for the scrubber, in addition to the default words.
    'scrub_fields' => [],

    // Exception classes that the SDK does not send. The dontReport list of
    // the app applies first.
    'ignore_exceptions' => [],

    // Path prefixes, relative to base_path(). With no rule, the server
    // decides which frames are in the app.
    'in_app_include' => [],
    'in_app_exclude' => [],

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

    // auto, request or worker. auto sends one time with no retry in a web
    // request, and in batches with retries in the console (queue workers).
    'mode' => env('RUSTYBAR_MODE', 'auto'),

    // The total timeout and the connect timeout of one request, in seconds.
    'timeout' => 2.0,
    'connect_timeout' => 1.0,

    // The cache store for the turn-off state and the rate limits. null is the
    // default store. Use a store that all workers share, for example redis.
    // The key names have a hash of the URL and the key.
    'cache_store' => env('RUSTYBAR_CACHE_STORE'),

];
