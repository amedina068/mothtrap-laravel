<?php

declare(strict_types=1);

// An app with a provider that uses the log or fails in register().

use Mothtrap\Laravel\MothtrapManager;
use Mothtrap\Laravel\MothtrapServiceProvider;
use Mothtrap\Laravel\Tests\Fixtures\EarlyProvider;
use Orchestra\Testbench\Foundation\Application as Testbench;

require __DIR__ . '/../../../vendor/autoload.php';

$app = Testbench::create(
    resolvingCallback: static function ($app): void {
        $app->booting(static function () use ($app): void {
            echo $app->resolved(MothtrapManager::class) ? "client before boot\n" : "no client before boot\n";
        });
    },
    options: ['extra' => ['providers' => [MothtrapServiceProvider::class, EarlyProvider::class]]],
);
echo "the app runs\n";
