<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Tests;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Route;
use LogicException;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use RuntimeException;

final class ExceptionReportingTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        Route::get('/orders/{order}', static function (): never {
            throw new RuntimeException('Card declined');
        })->name('orders.show');
        Route::post('/checkout', [Fixtures\CheckoutController::class, 'store'])->name('checkout.store');
    }

    public function test_an_unhandled_exception_goes_through_the_laravel_handler(): void
    {
        $this->get('/orders/7?coupon=summer', ['Authorization' => 'Bearer secret', 'X-Custom' => 'x', 'Accept' => 'text/html'])->assertStatus(500);
        $event = $this->onlyEvent();

        $exception = $event['exceptions'][0];
        self::assertSame(RuntimeException::class, $exception['type']);
        self::assertSame('Card declined', $exception['message']);
        self::assertSame(['type' => 'laravel.exception_handler', 'handled' => false], $exception['mechanism']);
        self::assertSame('GET /orders/{order}', $event['transaction']);
        self::assertSame('orders.show', $event['contexts']['framework']['route_name']);
        self::assertSame('orders/{order}', $event['contexts']['framework']['route_uri']);
        self::assertSame('laravel', $event['contexts']['framework']['name']);
        self::assertSame('GET', $event['request']['method']);
        self::assertSame('http://localhost/orders/7', $event['request']['url']);
        self::assertSame(['coupon' => 'summer'], $event['request']['query']);
        self::assertArrayNotHasKey('Authorization', $event['request']['headers']);
        self::assertArrayNotHasKey('X-Custom', $event['request']['headers']);
        self::assertSame('text/html', $event['request']['headers']['Accept']);
        self::assertSame('policy', $event['request']['body_omitted']);
        self::assertSame('shop@1.0.0', $event['release']);
        self::assertSame('testing', $event['environment']);
    }

    public function test_the_controller_action_and_the_route_breadcrumb_are_there(): void
    {
        $this->post('/checkout', ['password' => 'hunter2'])->assertStatus(500);
        $event = $this->onlyEvent();

        self::assertSame('POST /checkout', $event['transaction']);
        self::assertSame(Fixtures\CheckoutController::class . '@store', $event['contexts']['framework']['action']);
        self::assertSame('POST /checkout', $event['breadcrumbs'][0]['message']);
        self::assertSame('navigation', $event['breadcrumbs'][0]['type']);
        self::assertSame(Fixtures\CheckoutController::class . '::store', $event['exceptions'][0]['frames'][0]['function']);
    }

    protected function bodyAlways($app): void
    {
        $app['config']->set('rustybar.request_body', 'always');
    }

    protected function ignoreRuntime($app): void
    {
        $app['config']->set('rustybar.ignore_exceptions', [RuntimeException::class]);
    }

    #[DefineEnvironment('bodyAlways')]
    public function test_the_body_policy_always_sends_a_scrubbed_body(): void
    {
        $this->postJson('/checkout', ['email' => 'ana@example.com', 'password' => 'hunter2'])->assertStatus(500);
        $event = $this->onlyEvent();

        self::assertSame(['email' => 'ana@example.com', 'password' => '[Filtered]'], $event['request']['body']);
    }

    public function test_dont_report_applies_before_the_sdk(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);
        $handler->ignore(LogicException::class);
        $handler->report(new LogicException('ignored'));

        self::assertSame([], $this->sentEvents());
    }

    public function test_one_exception_reported_two_times_makes_one_event(): void
    {
        $error = new RuntimeException('twice');
        report($error);
        report($error);

        self::assertCount(1, $this->sentEvents());
    }

    #[DefineEnvironment('ignoreRuntime')]
    public function test_ignore_exceptions_of_the_config_drops_the_event(): void
    {
        report(new RuntimeException('ignored'));
        report(new LogicException('kept'));

        self::assertSame(['kept'], array_map(static fn(array $event) => $event['exceptions'][0]['message'], $this->sentEvents()));
    }
}
