<?php

declare(strict_types=1);

// The start of config/rustybar.php of rustybar-laravel 0.1, as an app
// published it. OldNamesTest loads it to test the fallback.

return [
    'url' => env('RUSTYBAR_URL'),
    'key' => env('RUSTYBAR_KEY'),
    'enabled' => env('RUSTYBAR_ENABLED', true),
    'environment' => env('RUSTYBAR_ENVIRONMENT', env('APP_ENV', 'production')),
    'release' => env('RUSTYBAR_RELEASE', static fn(): ?string => Rustybar\Release::fromGit(base_path())),
    'send_user_email' => (bool) env('RUSTYBAR_SEND_USER_EMAIL', false),
];
