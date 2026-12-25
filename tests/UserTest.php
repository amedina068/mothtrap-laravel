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
use Mothtrap\Laravel\Tests\Fixtures\LogLines;
use Mothtrap\Laravel\Tests\Fixtures\Member;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PDOException;
use PHPUnit\Framework\Attributes\TestWith;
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
        self::assertSame(['id' => '42', 'ip_address' => '127.0.0.1'], $this->onlyEvent()['user']);
    }

    #[DefineEnvironment('sessionUser')]
    public function test_a_deleted_user_makes_no_second_query(): void
    {
        self::assertCount(1, $this->queriesOf('/deleted'));
        self::assertSame(['id' => '42', 'ip_address' => '127.0.0.1'], $this->onlyEvent()['user']);
    }

    #[DefineEnvironment('sendEmailAndName')]
    public function test_a_strict_model_with_missing_attributes_keeps_its_id(): void
    {
        Model::shouldBeStrict();
        try {
            $user = (new Member())->newFromBuilder(['id' => 42, 'email' => 'ana@example.com']);
            $this->actingAs($user)->get('/boom');

            self::assertSame(['id' => '42', 'email' => 'ana@example.com', 'ip_address' => '127.0.0.1'], $this->onlyEvent()['user']);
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

    public function test_the_default_user_has_only_the_id_and_the_address(): void
    {
        $this->actingAs($this->user())->get('/boom');

        self::assertSame(['id' => '42', 'ip_address' => '127.0.0.1'], $this->onlyEvent()['user']);
    }

    #[DefineEnvironment('sendEmail')]
    public function test_the_email_option_adds_the_email(): void
    {
        $this->actingAs($this->user())->get('/boom');

        self::assertSame(['id' => '42', 'email' => 'ana@example.com', 'ip_address' => '127.0.0.1'], $this->onlyEvent()['user']);
    }

    #[DefineEnvironment('sendIp')]
    public function test_the_ip_option_sends_the_ip_of_the_request(): void
    {
        $this->actingAs($this->user())->get('/boom', ['REMOTE_ADDR' => '203.0.113.9']);

        self::assertSame(['id' => '42', 'ip_address' => '203.0.113.9'], $this->onlyEvent()['user']);
    }

    public function test_a_guest_has_only_the_address(): void
    {
        $this->get('/boom');

        self::assertSame(['ip_address' => '127.0.0.1'], $this->onlyEvent()['user']);
    }

    #[DefineEnvironment('sendEmail')]
    public function test_a_custom_resolver_replaces_the_default(): void
    {
        Mothtrap::resolveUserUsing(static fn(Authenticatable $user): array => ['id' => 'user-' . $user->getAuthIdentifier(), 'email' => 'masked@example.com']);
        $this->actingAs($this->user())->get('/boom');

        self::assertSame(['id' => 'user-42', 'email' => 'masked@example.com', 'ip_address' => '127.0.0.1'], $this->onlyEvent()['user']);
    }

    public function test_a_user_on_the_scope_wins(): void
    {
        Mothtrap::configureScope(static fn($scope) => $scope->setUser(['id' => 7]));
        $this->actingAs($this->user())->get('/boom');

        self::assertSame(['id' => '7', 'ip_address' => '127.0.0.1'], $this->onlyEvent()['user']);
    }

    #[DefineEnvironment('allUserFields')]
    public function test_a_resolver_that_throws_keeps_only_the_id(): void
    {
        Mothtrap::resolveUserUsing(static fn(): array => throw new RuntimeException('no connection'));
        Route::get('/query', static fn() => throw new QueryException('mysql', 'select 1', [], new PDOException('SQLSTATE[HY000]: gone away')));
        $this->actingAs($this->user())->get('/query')->assertStatus(500);
        $event = $this->onlyEvent();

        self::assertSame(QueryException::class, $event['exceptions'][0]['type']);
        self::assertSame('SQLSTATE[HY000]: gone away', $event['exceptions'][0]['message']);
        self::assertSame('42', $event['user']['id']);
        self::assertSame(['id'], array_values(array_diff(array_keys($event['user']), ['ip_address'])));
        self::assertSame('GET /query', $event['transaction']);
        self::assertStringEndsWith('/query', $event['request']['url']);
    }

    protected function allUserFields($app): void
    {
        $this->sendEmailAndName($app);
        $this->sendIp($app);
    }

    /**
     * The fields that an app gives, and the same fields in the event.
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private static function complete(): array
    {
        $known = ['id' => '7', 'email' => 'eva@example.com', 'username' => 'eva', 'name' => 'Eva Ruiz', 'ip_address' => '198.51.100.7'];
        $own = ['phone' => '+52 55 1234 5678', 'plan' => 'pro', 'team' => ['id' => 3, 'owner' => 'leo@example.com']];

        return [
            ['id' => 7] + $known + $own + ['api_token' => 'abc', 'login' => ['password' => 'x1', 'last' => 'today']],
            $known + ['data' => $own + ['api_token' => '[Filtered]', 'login' => ['password' => '[Filtered]', 'last' => 'today']]],
        ];
    }

    public function test_each_field_that_the_app_gives_goes_out_with_no_option(): void
    {
        [$given, $sent] = self::complete();
        Mothtrap::setUser($given);
        $this->actingAs($this->user())->get('/boom');

        self::assertSame($sent, $this->onlyEvent()['user']);
    }

    public function test_each_field_of_the_resolver_goes_out_with_no_option(): void
    {
        [$given, $sent] = self::complete();
        Mothtrap::resolveUserUsing(static fn(): array => $given);
        $this->actingAs($this->user())->get('/boom');

        self::assertSame($sent, $this->onlyEvent()['user']);
    }

    #[DefineEnvironment('allUserFields')]
    public function test_the_options_add_each_field_of_the_found_user(): void
    {
        $user = new GenericUser(['id' => 42, 'email' => 'ana@example.com', 'name' => 'Ana', 'username' => 'ana1', 'phone' => '55 1234']);
        $this->actingAs($user)->get('/boom', ['REMOTE_ADDR' => '203.0.113.9']);

        self::assertSame(['id' => '42', 'email' => 'ana@example.com', 'username' => 'ana1', 'name' => 'Ana', 'ip_address' => '203.0.113.9'], $this->onlyEvent()['user']);
    }

    #[DefineEnvironment('allUserFields')]
    public function test_the_user_of_the_app_does_not_get_the_fields_of_the_found_user(): void
    {
        Mothtrap::setUser(['id' => 7, 'ip_address' => '198.51.100.7']);
        $this->actingAs($this->user())->get('/boom', ['REMOTE_ADDR' => '203.0.113.9']);

        self::assertSame(['id' => '7', 'ip_address' => '198.51.100.7'], $this->onlyEvent()['user']);
    }

    #[DefineEnvironment('allUserFields')]
    public function test_a_removed_user_does_not_come_back(): void
    {
        Mothtrap::setUser(['id' => 7]);
        Mothtrap::setUser(null);
        $this->actingAs($this->user())->get('/boom');

        self::assertArrayNotHasKey('user', $this->onlyEvent());
    }

    #[DefineEnvironment('allUserFields')]
    public function test_a_resolver_that_returns_null_gives_no_user(): void
    {
        Mothtrap::resolveUserUsing(static fn(): ?array => null);
        $this->actingAs($this->user())->get('/boom');

        self::assertArrayNotHasKey('user', $this->onlyEvent());
    }

    public function test_the_fields_of_the_app_with_no_id_stay_with_the_resolver(): void
    {
        Mothtrap::resolveUserUsing(static fn(Authenticatable $user): array => ['id' => $user->getAuthIdentifier(), 'plan' => 'free']);
        Mothtrap::setUser(['plan' => 'pro']);
        $this->actingAs($this->user())->get('/boom');

        self::assertSame(['id' => '42', 'ip_address' => '127.0.0.1', 'data' => ['plan' => 'pro']], $this->onlyEvent()['user']);
    }

    protected function logLines($app): void
    {
        LogLines::$lines = [];
        $this->override($app, ['mothtrap.logger' => [LogLines::class, 'add']]);
    }

    #[DefineEnvironment('logLines')]
    #[TestWith(['a text', 'string'])]
    #[TestWith([12, 'int'])]
    #[TestWith([false, 'bool'])]
    public function test_a_resolver_with_a_wrong_type_keeps_only_the_id_and_logs_why(mixed $value, string $type): void
    {
        Mothtrap::resolveUserUsing(static fn(): mixed => $value);
        $this->actingAs($this->user())->get('/boom');

        self::assertSame(['id' => '42', 'ip_address' => '127.0.0.1'], $this->onlyEvent()['user']);
        self::assertCount(1, LogLines::$lines);
        self::assertStringContainsString("resolveUserUsing() failed, so the event has only the id of the user: it returned {$type}, and not an array or null", LogLines::$lines[0]);
    }

    #[DefineEnvironment('allUserFields')]
    public function test_a_model_gives_only_its_id(): void
    {
        $user = (new Member())->newFromBuilder(['id' => 42, 'email' => 'ana@example.com', 'name' => 'Ana']);
        Mothtrap::setUser($user);
        Mothtrap::captureMessage('set');
        Mothtrap::setUser([]);
        Mothtrap::resolveUserUsing(static fn(Authenticatable $user): Authenticatable => $user);
        auth()->setUser($user);
        Mothtrap::captureMessage('resolved');
        [$set, $resolved] = $this->sentEvents();

        self::assertSame(['id' => '42'], $set['user']);
        self::assertSame(['id' => '42'], $resolved['user']);
    }

    public function test_a_model_in_a_field_of_the_user_gives_its_class_and_its_key(): void
    {
        Mothtrap::setUser(['id' => 7, 'boss' => (new Member())->newFromBuilder(['id' => 42, 'email' => 'ana@example.com'])]);
        Mothtrap::captureMessage('x');

        self::assertSame(['id' => '7', 'data' => ['boss' => ['__class' => Member::class, 'id' => 42]]], $this->onlyEvent()['user']);
    }

    public function test_an_event_starts_no_guard_no_session_and_no_query(): void
    {
        $services = fn(): array => array_map($this->app->resolved(...), ['auth', 'session', 'session.store', 'db']);
        $before = $services();
        Mothtrap::captureMessage('x');

        self::assertSame($before, $services());
        self::assertFalse($before[0]);
        self::assertArrayNotHasKey('user', $this->onlyEvent());
    }

    public function test_reset_forgets_the_logged_in_user_of_a_daemon(): void
    {
        auth()->setUser($this->user());
        Mothtrap::captureMessage('first');
        Mothtrap::reset();
        Mothtrap::captureMessage('second');
        auth()->setUser(new GenericUser(['id' => 43]));
        Mothtrap::captureMessage('third');
        [$first, $second, $third] = $this->sentEvents();

        self::assertSame(['id' => '42'], $first['user']);
        self::assertArrayNotHasKey('user', $second);
        self::assertSame(['id' => '43'], $third['user']);
    }
}
