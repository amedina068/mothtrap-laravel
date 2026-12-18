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

    'sample_rate' => (float) env('MOTHTRAP_SAMPLE_RATE', env('RUSTYBAR_SAMPLE_RATE', 1.0)),

    // Personal data. The SDK sends only user.id unless you turn these on.
    'send_user_email' => (bool) env('MOTHTRAP_SEND_USER_EMAIL', env('RUSTYBAR_SEND_USER_EMAIL', false)),
    'send_user_name' => (bool) env('MOTHTRAP_SEND_USER_NAME', env('RUSTYBAR_SEND_USER_NAME', false)),
    'send_user_ip' => (bool) env('MOTHTRAP_SEND_USER_IP', env('RUSTYBAR_SEND_USER_IP', false)),

    // never, small (10 KiB or less) or always (64 KiB or less).
    'request_body' => env('MOTHTRAP_REQUEST_BODY', env('RUSTYBAR_REQUEST_BODY', 'never')),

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
    'mode' => env('MOTHTRAP_MODE', env('RUSTYBAR_MODE', 'auto')),

    // The total timeout and the connect timeout of one request, in seconds.
    'timeout' => 2.0,
    'connect_timeout' => 1.0,

    // The cache store for the turn-off state and the rate limits. null is the
    // default store. Use a store that all workers share, for example redis.
    // The key names have a hash of the URL and the key.
    'cache_store' => env('MOTHTRAP_CACHE_STORE', env('RUSTYBAR_CACHE_STORE')),

];
