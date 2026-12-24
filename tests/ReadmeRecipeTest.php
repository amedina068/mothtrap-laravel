<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Support\Facades\Route;
use Mothtrap\Laravel\Facades\Mothtrap;
use Mothtrap\Laravel\MothtrapServiceProvider;
use Mothtrap\Laravel\Tests\Fixtures\MemoryTransportProvider;
use Mothtrap\Transport\TransportInterface;
use Orchestra\Testbench\TestCase;
use RuntimeException;

/**
 * The example of the README section "Tests of your app", in an app with no
 * URL and no key.
 */
final class ReadmeRecipeTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [MothtrapServiceProvider::class, MemoryTransportProvider::class];
    }

    public function test_an_app_reads_its_events_in_a_test(): void
    {
        Route::get('/broken', static fn() => throw new RuntimeException('broken'));

        $this->get('/broken')->assertStatus(500);

        Mothtrap::flush();
        $events = $this->app->make(TransportInterface::class)->events();
        self::assertSame('RuntimeException', $events[0]['exceptions'][0]['type']);
    }
}
