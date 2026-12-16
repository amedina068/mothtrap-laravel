<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Tests;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use RuntimeException;
use Rustybar\Laravel\Facades\Rustybar;

final class UserTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        Route::get('/boom', static function (): never {
            throw new RuntimeException('boom');
        });
    }

    private function user(): GenericUser
    {
        return new GenericUser(['id' => 42, 'email' => 'ana@example.com', 'name' => 'Ana', 'password' => 'x', 'remember_token' => null]);
    }

    protected function sendEmail($app): void
    {
        $app['config']->set('rustybar.send_user_email', true);
    }

    protected function sendIp($app): void
    {
        $app['config']->set('rustybar.send_user_ip', true);
    }

    public function test_the_default_user_has_only_the_id(): void
    {
        $this->actingAs($this->user())->get('/boom');

        self::assertSame(['id' => 42], $this->onlyEvent()['user']);
    }

    #[DefineEnvironment('sendEmail')]
    public function test_the_email_option_adds_the_email(): void
    {
        $this->actingAs($this->user())->get('/boom');

        self::assertSame(['id' => 42, 'email' => 'ana@example.com'], $this->onlyEvent()['user']);
    }

    #[DefineEnvironment('sendIp')]
    public function test_the_ip_option_adds_the_ip_of_the_request(): void
    {
        $this->actingAs($this->user())->get('/boom', ['REMOTE_ADDR' => '203.0.113.9']);

        self::assertSame(['id' => 42, 'ip_address' => '203.0.113.9'], $this->onlyEvent()['user']);
    }

    public function test_a_guest_has_no_user(): void
    {
        $this->get('/boom');

        self::assertArrayNotHasKey('user', $this->onlyEvent());
    }

    #[DefineEnvironment('sendEmail')]
    public function test_a_custom_resolver_replaces_the_default(): void
    {
        Rustybar::resolveUserUsing(static fn(Authenticatable $user): array => ['id' => 'user-' . $user->getAuthIdentifier(), 'email' => 'masked@example.com']);
        $this->actingAs($this->user())->get('/boom');

        self::assertSame(['id' => 'user-42', 'email' => 'masked@example.com'], $this->onlyEvent()['user']);
    }

    public function test_a_user_on_the_scope_wins(): void
    {
        Rustybar::configureScope(static fn($scope) => $scope->setUser(['id' => 7]));
        $this->actingAs($this->user())->get('/boom');

        self::assertSame(['id' => 7], $this->onlyEvent()['user']);
    }
}
