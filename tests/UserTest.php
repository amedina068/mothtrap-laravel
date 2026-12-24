<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Auth\GenericUser;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Mothtrap\Laravel\Facades\Mothtrap;
use Mothtrap\Laravel\Tests\Fixtures\Member;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PDOException;
use RuntimeException;

final class UserTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        Route::get('/boom', static function (): never {
            throw new RuntimeException('boom');
        });
        // The app uses the guard, but it does not load the user. These routes
        // throw nothing, because Laravel loads the user when it logs an
        // exception.
        Route::middleware('web')->get('/guard', static function (): string {
            auth()->guard();

            return (string) Mothtrap::captureMessage('A message');
        });
        // The user of the session is deleted.
        Route::middleware('web')->get('/deleted', static function (): string {
            self::assertNull(auth()->user());

            return (string) Mothtrap::captureMessage('A message');
        });
    }

    private function user(): GenericUser
    {
        return new GenericUser(['id' => 42, 'email' => 'ana@example.com', 'name' => 'Ana', 'password' => 'x', 'remember_token' => null]);
    }

    protected function sessionUser($app): void
    {
        $this->override($app, [
            'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'database.default' => 'testing',
            'session.driver' => 'array',
            'auth.providers.users' => ['driver' => 'eloquent', 'model' => Member::class],
        ]);
    }

    protected function sendEmailAndName($app): void
    {
        $app['config']->set('mothtrap.send_user_email', true);
        $app['config']->set('mothtrap.send_user_name', true);
    }

    /**
     * @return list<string> The SQL queries of the request.
     */
    private function queriesOf(string $url): array
    {
        Schema::create('members', static function (Blueprint $table): void {
            $table->id();
        });
        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $guard = auth()->guard();
        self::assertInstanceOf(SessionGuard::class, $guard);
        $this->withSession([$guard->getName() => 42])->get($url)->assertOk();

        return $queries;
    }

    #[DefineEnvironment('sessionUser')]
    public function test_the_package_never_loads_the_user_and_sends_the_id_of_the_session(): void
    {
        self::assertSame([], $this->queriesOf('/guard'));
        self::assertSame(['id' => 42], $this->onlyEvent()['user']);
    }

    #[DefineEnvironment('sessionUser')]
    public function test_a_deleted_user_makes_no_second_query(): void
    {
        self::assertCount(1, $this->queriesOf('/deleted'));
        self::assertSame(['id' => 42], $this->onlyEvent()['user']);
    }

    #[DefineEnvironment('sendEmailAndName')]
    public function test_a_strict_model_with_missing_attributes_keeps_its_id(): void
    {
        Model::shouldBeStrict();
        try {
            $user = (new Member())->newFromBuilder(['id' => 42, 'email' => 'ana@example.com']);
            $this->actingAs($user)->get('/boom');

            self::assertSame(['id' => 42, 'email' => 'ana@example.com'], $this->onlyEvent()['user']);
        } finally {
            Model::shouldBeStrict(false);
        }
    }

    protected function sendEmail($app): void
    {
        $app['config']->set('mothtrap.send_user_email', true);
    }

    protected function sendIp($app): void
    {
        $app['config']->set('mothtrap.send_user_ip', true);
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
        Mothtrap::resolveUserUsing(static fn(Authenticatable $user): array => ['id' => 'user-' . $user->getAuthIdentifier(), 'email' => 'masked@example.com']);
        $this->actingAs($this->user())->get('/boom');

        self::assertSame(['id' => 'user-42', 'email' => 'masked@example.com'], $this->onlyEvent()['user']);
    }

    public function test_a_user_on_the_scope_wins(): void
    {
        Mothtrap::configureScope(static fn($scope) => $scope->setUser(['id' => 7]));
        $this->actingAs($this->user())->get('/boom');

        self::assertSame(['id' => 7], $this->onlyEvent()['user']);
    }

    public function test_a_resolver_that_throws_loses_only_the_user(): void
    {
        Mothtrap::resolveUserUsing(static fn(): array => throw new RuntimeException('no connection'));
        Route::get('/query', static fn() => throw new QueryException('mysql', 'select 1', [], new PDOException('SQLSTATE[HY000]: gone away')));
        $this->actingAs($this->user())->get('/query')->assertStatus(500);
        $event = $this->onlyEvent();

        self::assertSame(QueryException::class, $event['exceptions'][0]['type']);
        self::assertSame('SQLSTATE[HY000]: gone away', $event['exceptions'][0]['message']);
        self::assertArrayNotHasKey('user', $event);
        self::assertSame('GET /query', $event['transaction']);
        self::assertStringEndsWith('/query', $event['request']['url']);
    }
}
