<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Stringable;
use Mothtrap\Laravel\Facades\Mothtrap;
use Mothtrap\Laravel\Tests\Fixtures\CountCast;
use Mothtrap\Laravel\Tests\Fixtures\Customer;
use Mothtrap\Laravel\Tests\Fixtures\LogLines;
use Mothtrap\Laravel\Tests\Fixtures\ScriptedJob;
use Mothtrap\Level;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;

/**
 * The key "user" of the log channel and of config/mothtrap.php.
 */
final class UserListTest extends TestCase
{
    use WithConsoleEvents;

    /** @var list<string> */
    private array $queries = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        LogLines::$lines = [];
        $app['config']->set('database.default', 'testing');
        $app['config']->set('mothtrap.logger', [LogLines::class, 'add']);
        $app['config']->set('auth.providers.users', ['driver' => 'eloquent', 'model' => Customer::class]);
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('members', static function (Blueprint $table): void {
            $table->id();
            foreach (['nickname', 'name', 'email', 'plan', 'password', 'remember_token'] as $column) {
                $table->string($column)->nullable();
            }
            $table->unsignedInteger('boss_id')->nullable();
        });
        DB::table('members')->insert([
            ['id' => 1, 'nickname' => 'leo', 'name' => 'Leo', 'boss_id' => null] + ['email' => null, 'plan' => null, 'password' => null, 'remember_token' => null],
            ['id' => 42, 'nickname' => 'ana1', 'name' => 'Ana Ruiz', 'boss_id' => 1, 'email' => 'ana@example.com', 'plan' => 'pro', 'password' => 'hash-of-ana', 'remember_token' => 'remember-ana'],
        ]);
        DB::listen(function (QueryExecuted $query): void {
            $this->queries[] = $query->sql;
        });
    }

    protected function defineRoutes($router): void
    {
        Route::get('/boom', static fn(): never => throw new RuntimeException('boom'));
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<mixed>|null
     */
    private function userWith(array $config, ?Authenticatable $user = null): ?array
    {
        config($config);
        auth()->setUser($user ?? Customer::query()->findOrFail(42));
        $this->queries = [];
        Mothtrap::captureMessage('A message');
        $events = $this->sentEvents();
        self::assertSame([], $this->queries);

        return end($events)['user'] ?? null;
    }

    public function test_the_list_of_the_log_channel_chooses_the_fields(): void
    {
        self::assertSame(
            ['id' => '42', 'email' => 'ana@example.com', 'username' => 'ana1', 'data' => ['plan' => 'pro']],
            $this->userWith(['logging.channels.mothtrap.user' => ['id', 'username' => 'nickname', 'email', 'plan']]),
        );
    }

    public function test_the_list_can_be_in_the_config_of_the_package(): void
    {
        self::assertSame(['id' => '42', 'name' => 'Ana Ruiz'], $this->userWith(['mothtrap.user' => ['id', 'name']]));
        self::assertSame([], LogLines::$lines);
    }

    public function test_the_log_channel_wins(): void
    {
        self::assertSame(
            ['id' => '42', 'data' => ['plan' => 'pro']],
            $this->userWith(['mothtrap.user' => ['name'], 'logging.channels.mothtrap.user' => ['plan']]),
        );
    }

    public function test_the_first_channel_with_the_key_gives_the_list(): void
    {
        config(['logging.channels' => [
            'stack' => ['driver' => 'stack', 'channels' => ['errors', 'payments', 'daily']],
            'daily' => ['driver' => 'single', 'user' => ['email']],
            'errors' => ['driver' => 'mothtrap', 'level' => 'error'],
            'payments' => ['driver' => 'mothtrap', 'level' => 'info', 'user' => ['name']],
            'other' => ['driver' => 'mothtrap', 'user' => ['plan']],
        ]]);

        self::assertSame(['id' => '42', 'name' => 'Ana Ruiz'], $this->userWith([]));
    }

    #[TestWith([[]])]
    #[TestWith([''])]
    #[TestWith([['id']])]
    #[TestWith(['id'])]
    public function test_an_empty_list_gives_only_the_id_and_no_option_adds_a_field(mixed $list): void
    {
        self::assertSame(['id' => '42'], $this->userWith(['logging.channels.mothtrap.user' => $list]));
    }

    protected function userOptions($app): void
    {
        $this->override($app, ['mothtrap.send_user_email' => true, 'mothtrap.send_user_name' => true]);
    }

    #[DefineEnvironment('userOptions')]
    public function test_the_list_wins_over_the_options(): void
    {
        self::assertSame(['id' => '42'], $this->userWith(['logging.channels.mothtrap.user' => []]));
        self::assertSame(['id' => '42', 'data' => ['plan' => 'pro']], $this->userWith(['logging.channels.mothtrap.user' => ['plan']]));
        self::assertSame(['id' => '42', 'email' => 'ana@example.com', 'name' => 'Ana Ruiz'], $this->userWith(['logging.channels.mothtrap.user' => null]));
    }

    /**
     * userWith() makes sure that no query runs. The last three names are a
     * relation and two accessors with a query.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_a_name_with_no_loaded_value_gives_no_field_and_makes_no_query(bool $strict): void
    {
        Model::shouldBeStrict($strict);
        try {
            self::assertSame(
                ['id' => '42', 'data' => ['label' => 'ana1 #42']],
                $this->userWith(['logging.channels.mothtrap.user' => ['label', 'no_such_name', 'save', 'broken', 'boss', 'boss_name', 'order_count']]),
            );
        } finally {
            Model::shouldBeStrict(false);
        }
        // The accessors still work for the app.
        $user = auth()->user();
        self::assertInstanceOf(Customer::class, $user);
        self::assertSame([2, 'Leo'], [$user->order_count, $user->boss_name]);
    }

    protected function otherConnection($app): void
    {
        $file = tempnam(sys_get_temp_dir(), 'mothtrap');
        self::assertIsString($file);
        $app['config']->set('database.connections.other', ['driver' => 'sqlite', 'database' => $file]);
        $this->beforeApplicationDestroyed(static fn(): bool => unlink($file));
    }

    /**
     * The table exists, so the attribute has a value when the query runs.
     */
    #[DefineEnvironment('otherConnection')]
    public function test_a_new_connection_makes_no_query(): void
    {
        $make = static fn() => Schema::connection('other')->create('members', static fn(Blueprint $table) => $table->id());
        $make();
        $customer = Customer::query()->findOrFail(42);
        self::assertSame(0, $customer->getAttribute('other_count'));

        for ($n = 0; $n < 2; $n++) {
            DB::purge('other');
            self::assertSame(['id' => '42', 'username' => 'ana1'], $this->userWith(['logging.channels.mothtrap.user' => ['other_count', 'username' => 'nickname']], $customer));
        }
        // The guard does nothing while the app runs.
        self::assertSame(0, $customer->getAttribute('other_count'));
        DB::purge('other');
        self::assertSame(0, $customer->getAttribute('other_count'));
    }

    public function test_a_cast_makes_no_query(): void
    {
        $customer = Customer::query()->findOrFail(42)->mergeCasts(['plan' => CountCast::class]);
        self::assertSame(2, $customer->getAttribute('plan'));

        self::assertSame(['id' => '42', 'username' => 'ana1'], $this->userWith(['logging.channels.mothtrap.user' => ['plan', 'username' => 'nickname']], $customer));
    }

    public function test_an_event_in_an_accessor_does_not_open_the_guard(): void
    {
        config(['logging.channels.mothtrap.user' => ['noisy_count']]);
        auth()->setUser(Customer::query()->findOrFail(42));
        $this->queries = [];

        self::assertSame(['id' => '42'], Mothtrap::currentUser());
        self::assertSame([], $this->queries);
        self::assertSame(['id' => '42'], $this->onlyEvent()['user']);
    }

    /**
     * An id can be a value object of the app, or an enum.
     */
    public function test_an_object_as_the_id_gives_its_text(): void
    {
        foreach ([[new Stringable('u-1'), ['id' => 'u-1', 'name' => 'Ana']], [new Stringable('u-2'), ['id' => 'u-2', 'name' => 'Ana']], [Level::Error, ['id' => 'error', 'name' => 'Ana']], [new stdClass(), ['name' => 'Ana']]] as [$id, $expected]) {
            $user = new GenericUser(['id' => $id, 'name' => 'Ana']);
            self::assertSame($expected, $this->userWith(['logging.channels.mothtrap.user' => ['name']], $user));
        }
        config(['logging.channels.mothtrap.user' => null]);
        self::assertSame(['id' => 'u-1'], $this->userWith([], new GenericUser(['id' => new Stringable('u-1'), 'name' => 'Ana'])));
    }

    /**
     * With invalid UTF-8, @json() prints nothing, and the script has an error.
     */
    public function test_current_user_is_valid_in_a_page(): void
    {
        auth()->setUser(new GenericUser(['id' => 42, 'name' => "Jos\xE9", 'city' => ["M\xE9xico" => "M\xE9rida", 'size' => 1.0]]));
        config(['logging.channels.mothtrap.user' => ['name', 'city']]);
        $html = Blade::render('<script>window.mothtrapUser = @json(Mothtrap::currentUser());</script>');

        self::assertSame('<script>window.mothtrapUser = {"id":"42","name":"Jos\\ufffd","data":{"city":{"M\\ufffdxico":"M\\ufffdrida","size":1}}};</script>', $html);
        self::assertSame(1.0, Mothtrap::currentUser()['data']['city']['size'] ?? null);
    }

    public function test_an_accessor_can_read_a_relation_that_the_app_loaded(): void
    {
        $user = Customer::query()->with('boss')->findOrFail(42);

        self::assertSame(['id' => '42', 'data' => ['boss_name' => 'Leo']], $this->userWith(['logging.channels.mothtrap.user' => ['boss_name']], $user));
    }

    public function test_a_column_that_the_query_did_not_load_gives_no_field(): void
    {
        $user = Customer::query()->findOrFail(42, ['id', 'plan']);

        self::assertSame(['id' => '42', 'data' => ['plan' => 'pro']], $this->userWith(['logging.channels.mothtrap.user' => ['name', 'plan']], $user));
    }

    public function test_a_credential_in_the_list_is_filtered_also_with_an_alias(): void
    {
        self::assertSame(
            ['id' => '42', 'username' => '[Filtered]', 'data' => ['password' => '[Filtered]', 'remember_token' => '[Filtered]', 'note' => '[Filtered]']],
            $this->userWith(['logging.channels.mothtrap.user' => ['password', 'remember_token', 'username' => 'password', 'note' => 'remember_token']]),
        );
    }

    public function test_the_id_can_have_an_alias(): void
    {
        self::assertSame(['id' => 'ana1'], $this->userWith(['logging.channels.mothtrap.user' => ['id' => 'nickname']]));
        self::assertSame(['id' => '42'], $this->userWith(['logging.channels.mothtrap.user' => ['id' => 'no_such_name']]));
    }

    public function test_a_user_that_is_not_a_model_works(): void
    {
        $user = new GenericUser(['id' => 42, 'nickname' => 'ana1', 'password' => 'x']);

        self::assertSame(['id' => '42', 'username' => 'ana1'], $this->userWith(['logging.channels.mothtrap.user' => ['username' => 'nickname', 'plan']], $user));
    }

    public function test_the_resolver_and_set_user_win_over_the_list(): void
    {
        config(['logging.channels.mothtrap.user' => ['name']]);
        Mothtrap::resolveUserUsing(static fn(Authenticatable $user): array => ['id' => $user->getAuthIdentifier(), 'plan' => 'resolver']);
        self::assertSame(['id' => '42', 'data' => ['plan' => 'resolver']], $this->userWith([]));

        Mothtrap::setUser(['id' => 7]);
        self::assertSame(['id' => '7'], $this->userWith([]));
    }

    public function test_the_fields_of_the_app_with_no_id_stay_with_the_list(): void
    {
        Mothtrap::setUser(['team' => 'red']);

        self::assertSame(['id' => '42', 'name' => 'Ana Ruiz', 'data' => ['team' => 'red']], $this->userWith(['logging.channels.mothtrap.user' => ['name']]));
    }

    public function test_an_entry_that_is_not_a_text_is_ignored_with_one_line_in_the_log(): void
    {
        self::assertSame(['id' => '42', 'name' => 'Ana Ruiz'], $this->userWith(['logging.channels.mothtrap.user' => ['name', 7, 'plan' => ['x']]]));
        $lines = array_filter(LogLines::$lines, static fn(string $line): bool => str_contains($line, 'must be a list of attribute names'));
        self::assertCount(1, $lines);
        self::assertStringContainsString('the channel mothtrap in config/logging.php', implode($lines));
        self::assertStringContainsString('The SDK ignores: int, plan.', implode($lines));
    }

    /**
     * config:cache writes the config with var_export().
     */
    public function test_the_list_is_the_same_after_the_config_cache(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'mothtrap');
        file_put_contents($file, '<?php return ' . var_export(['driver' => 'mothtrap', 'user' => ['id', 'username' => 'nickname']], true) . ';');
        try {
            self::assertSame(['id' => '42', 'username' => 'ana1'], $this->userWith(['logging.channels.mothtrap' => require $file]));
        } finally {
            unlink($file);
        }
    }

    protected function nicknameList($app): void
    {
        $this->override($app, ['logging.channels.mothtrap.user' => ['username' => 'nickname']]);
    }

    #[DefineEnvironment('nicknameList')]
    public function test_the_list_applies_to_each_event_and_not_only_to_the_log_channel(): void
    {
        // The app logs to another channel, so no event goes through the channel.
        config(['logging.default' => 'null']);
        ScriptedJob::reset();
        ScriptedJob::$scripts['fails'] = static fn(): never => throw new RuntimeException('in the job');
        Artisan::command('members:fail', function (): void {
            report(new RuntimeException('in the command'));
        });
        $this->actingAs(Customer::query()->findOrFail(42));

        $this->get('/boom');
        try {
            ScriptedJob::dispatchSync('fails');
        } catch (RuntimeException $error) {
            report($error);
        }
        Artisan::call('members:fail');
        Log::channel('mothtrap')->error('in the channel');

        $events = $this->sentEvents();
        self::assertSame(['boom', 'in the job', 'in the command', 'in the channel'], array_map(static fn(array $event): string => $event['exceptions'][0]['message'] ?? $event['message']['formatted'], $events));
        self::assertSame(array_fill(0, 4, ['id' => '42', 'username' => 'ana1']), array_column($events, 'user'));
    }

    public function test_current_user_gives_the_fields_of_the_event(): void
    {
        self::assertNull(Mothtrap::currentUser());
        config(['logging.channels.mothtrap.user' => ['username' => 'nickname', 'plan', 'password']]);
        auth()->setUser(Customer::query()->findOrFail(42));
        $user = Mothtrap::currentUser();
        Mothtrap::captureMessage('x');

        self::assertSame(['id' => '42', 'username' => 'ana1', 'data' => ['plan' => 'pro', 'password' => '[Filtered]']], $user);
        self::assertSame($user, $this->onlyEvent()['user']);

        Mothtrap::setUser(['id' => 7, 'plan' => 'free']);
        self::assertSame(['id' => '7', 'data' => ['plan' => 'free']], Mothtrap::currentUser());
        Mothtrap::setUser(null);
        self::assertNull(Mothtrap::currentUser());
    }

    protected function sdkWithSession($app): void
    {
        $this->override($app, ['app.key' => 'base64:' . base64_encode(str_repeat('k', 32)), 'session.driver' => 'array', 'logging.channels.mothtrap.user' => ['username' => 'nickname']]);
    }

    protected function sessionOff($app): void
    {
        $this->sdkWithSession($app);
        $this->override($app, ['mothtrap.enabled' => false]);
    }

    #[DefineEnvironment('sdkWithSession')]
    public function test_current_user_loads_the_user_of_the_session(): void
    {
        $this->pageHasTheUser();
    }

    #[DefineEnvironment('sessionOff')]
    public function test_current_user_works_when_the_sdk_is_off(): void
    {
        $this->pageHasTheUser();
    }

    private function pageHasTheUser(): void
    {
        Route::middleware('web')->get('/page', static fn(): array => ['user' => Mothtrap::currentUser()]);
        $guard = auth()->guard();
        self::assertInstanceOf(\Illuminate\Auth\SessionGuard::class, $guard);

        $this->get('/page')->assertExactJson(['user' => null]);
        $this->withSession([$guard->getName() => 42])->get('/page')->assertExactJson(['user' => ['id' => '42', 'username' => 'ana1']]);
    }

    public function test_the_test_command_says_which_names_are_wrong(): void
    {
        config(['logging.channels.mothtrap.user' => ['id', 'username' => 'nickname', 'label', 'boss', 'full_name', 'ip_address']]);
        Artisan::call('mothtrap:test');
        $output = Artisan::output();

        self::assertStringContainsString('User fields: id, username (attribute nickname), label, boss, full_name, ip_address. The list is in the channel mothtrap in config/logging.php.', $output);
        self::assertStringContainsString('so the events do not have them: boss, full_name, ip_address.', $output);
        self::assertStringContainsString('MOTHTRAP_SEND_USER_IP=true', $output);
    }

    public function test_the_test_command_shows_how_to_choose_the_fields(): void
    {
        Artisan::call('mothtrap:test');
        self::assertStringContainsString("set 'user' => ['id', 'username'] in the mothtrap channel of config/logging.php", Artisan::output());

        Mothtrap::resolveUserUsing(static fn(): ?array => null);
        Artisan::call('mothtrap:test');
        self::assertStringContainsString('the callback of resolveUserUsing() chooses them', Artisan::output());
    }
}
