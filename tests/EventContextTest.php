<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Mothtrap\Laravel\ClientFactory;
use Mothtrap\Laravel\Integrations\SqlText;
use Mothtrap\Laravel\Logging\ExceptionText;
use Mothtrap\Options;
use Mothtrap\Transport\TransportInterface;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * The data that Laravel knows about an error: the database, the Livewire
 * component and the exception of a log line.
 */
final class EventContextTest extends TestCase
{
    public function test_a_database_error_has_the_connection_and_the_sql_with_no_values(): void
    {
        config(['database.connections.reports' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        try {
            DB::connection('reports')->table('users')->where('email', 'ana@example.com')->whereRaw("name = 'Ana Secret'")->whereIn('id', [1, 2, 3])->get();
            self::fail('The table does not exist.');
        } catch (QueryException $error) {
            report(new RuntimeException('The report failed.', 0, $error));
        }

        $event = $this->onlyEvent();
        self::assertSame([
            'connection' => 'reports',
            'sql' => 'select * from "users" where ? = ? and name = ? and ? in (?, ...)',
        ], (array) $event['contexts']['database']);
        self::assertSame(['The report failed.', 'SQLSTATE[HY000]: General error: 1 no such table: users'], array_values(array_unique(array_column($event['exceptions'], 'message'))));
        unset($event['exceptions']);
        self::assertStringNotContainsString('Secret', (string) json_encode($event));
        self::assertStringNotContainsString('ana@', (string) json_encode($event));
    }

    /**
     * @return iterable<array{string, string, string|null}>
     */
    public static function queries(): iterable
    {
        yield ['mysql', 'select * from `t1` where `a2` = ? limit 10', 'select * from `t1` where `a2` = ? limit ?'];
        yield ['mysql', "update t set a = 'it''s', b = 'x', c = 1.5", 'update t set a = ?, b = ?, c = ?'];
        yield ['mariadb', 'select * from t where a = "secret" and b = 2', 'select * from t where a = ? and b = ?'];
        yield ['mysql', "select `it's` from t where a = 'secret'", "select `it's` from t where a = ?"];
        yield ['mysql', 'select * from t where a = 4111111111111111e0 or b = .123456789 or c = -5551234567 or d = 0xAB12', 'select * from t where a = ? or b = ? or c = -? or d = ?'];
        yield ['pgsql', 'select "Name", "it\'s" from "t" where "id" = $1', 'select "Name", "it\'s" from "t" where "id" = $1'];
        yield ['pgsql', 'select $$secret$$, $a$it is $$ secret$a$ from t', 'select ?, ... from t'];
        yield ['pgsql', 'insert into t (a, b) values (?, ?), (?, ?)', 'insert into t (a, b) values (?, ...), (?, ...)'];
        yield ['sqlsrv', "select [it's] from [t] where [a] = N'secret' and b = \"secret\"", "select [it's] from [t] where [a] = ? and b = ?"];
        yield ['sqlite', 'select "a"."id", [it\'s] from "a" where "a"."id" = "b"."a_id" and "note" = "secret"', 'select "a"."id", [it\'s] from "a" where "a"."id" = "b"."a_id" and ? = ?'];
        // SQLite reads a text in double quotes as a value, if no column has this name.
        yield ['sqlite', 'insert into "t" ("a", "b") values ("x", 1, "hunter2")', 'insert into "t" (?, ...) values (?, ...)'];
        yield ['sqlite', 'select lower("hunter2"), "hunter2" || x from "main"."t" join "u" on 1', 'select lower(?), ? || x from "main"."t" join "u" on ?'];
        yield ['sqlite', 'select * from t where a is distinct  from "hunter2" or a in (?, "hunter2")', 'select * from t where a is distinct  from ? or a in (?, ...)'];
        yield ['sqlite', 'update "t" set a = coalesce(null, "hunter2") where a between ? and "hunter2" .5', 'update "t" set a = coalesce(null, ?) where a between ? and ? ?'];

        // A comment can have a quote.
        yield ['mysql', "-- don't count\nupdate users set password = 'hunter2' where id = ?", 'update users set password = ? where id = ?'];
        yield ['mysql', "select /* the user's row */ * from users where note = 'hunter2' and x = ?", 'select   * from users where note = ? and x = ?'];
        yield ['mysql', "select * from t # it's ok\n where pin = 'hunter2'", "select * from t  \n where pin = ?"];
        yield ['mysql', "select 5--3, '--', 'hunter2'", 'select ?--?, ...'];
        yield ['pgsql', "--don't\nalter role bob with password 'hunter2'", 'alter role bob with password ?'];
        yield ['pgsql', "select 1 -- 6\" pipe\nfrom t where a = 'hunter2' and \"name\" = ?", "select ?  \nfrom t where a = ? and \"name\" = ?"];
        yield ['pgsql', "select data #> '{a}' from t where a = 'hunter2'", 'select data #> ? from t where a = ?'];
        yield ['sqlite', "select 1 -- it's\nfrom t where a = 'hunter2'", "select ?  \nfrom t where a = ?"];

        // Without certainty, the event has no SQL.
        yield ['mysql', "select 'a cut text", null];
        yield ['mysql', "select 'x\\' and b = 'hunter2'", null];
        yield ['pgsql', "select E'x\\' hunter2' and b = 1", null];
        yield ['pgsql', "select /* a /* b */ ' */ 'hunter2'", null];
        yield ['pgsql', 'select $a$ hunter2', null];
        yield ['pgsql', "select 1 -- a\r, 'hunter2' ", null];
        yield ['mysql', "select /*!50000 'hunter2' */ 1", null];
        yield ['mysql', 'select /* cut', null];
        yield ['pgsql', 'select $a$ x $A$ hunter2 $a$, 1', 'select ?, ...'];
        yield ['pgsql', 'select $A$ x $a$ hunter2 $a$ y $A$, 1', 'select ?, ...'];
        yield ['pgsql', 'select $é$ hunter2 $é$, $pé$hunter2$pé$', 'select ?, ...'];
        yield ['pgsql', 'select 1$b$hunter2$b$', null];
        yield ['pgsql', 'select é$b$ hunter2 $b$', null];
        yield ['pgsql', 'select $1$b$ hunter2 $b$', null];
        yield ['sqlite', 'select * from t where a = "hunter2', null];
        yield ['oracle', 'select 1', null];
        yield ['', 'select 1', null];
    }

    public function test_a_long_sql_costs_little_time(): void
    {
        $start = hrtime(true);
        foreach (['mysql', 'pgsql', 'sqlite', 'sqlsrv'] as $driver) {
            foreach (['/* ', '[', '"', "'", '$a$ $b$ ', '$a ', '-- ', '1_', 'from ', 'distinct from '] as $part) {
                SqlText::withoutValues(str_repeat($part, intdiv(255 * 1024, strlen($part))), $driver);
            }
            SqlText::withoutValues('/*' . str_repeat('* ', 125 * 1024) . '*/', $driver);
        }

        self::assertLessThan(2.0, (hrtime(true) - $start) / 1e9);
    }

    #[DataProvider('queries')]
    public function test_the_sql_has_no_values(string $driver, string $sql, ?string $expected): void
    {
        self::assertSame($expected, SqlText::withoutValues($sql, $driver));
    }

    public function test_the_driver_of_a_connection_with_a_url_is_the_driver_of_the_url(): void
    {
        // The config has the driver sqlite, and the URL has MySQL.
        config(['database.connections.main' => ['driver' => 'sqlite', 'url' => 'mysql://user:x@127.0.0.1:1/shop']]);
        $query = 'select * from users where note = "' . 'hunter2' . '"';
        report(new QueryException('main', $query, [], new PDOException('not connected')));
        self::assertSame(['connection' => 'main'], (array) $this->onlyEvent()['contexts']['database']);

        $this->transport->batches = [];
        DB::connection('main');
        report(new QueryException('main', $query, [], new PDOException('connected')));
        self::assertSame(['connection' => 'main', 'sql' => 'select * from users where note = ?'], (array) $this->onlyEvent()['contexts']['database']);
    }

    public function test_an_anonymous_query_exception_has_no_values_in_its_message(): void
    {
        report(new class ('mysql', 'select ?', ['secret' . '-value'], new PDOException('gone')) extends QueryException {});

        self::assertSame('gone', $this->onlyEvent()['exceptions'][0]['message']);
    }

    private function livewire(string ...$names): void
    {
        Route::post('/livewire-ab12/update', static fn() => throw new RuntimeException('component'))->name('livewire.update');
        $components = array_map(static fn(string $name): array => ['snapshot' => json_encode(['data' => [], 'memo' => ['name' => $name]]), 'calls' => []], $names);
        $this->postJson('/livewire-ab12/update', ['components' => $components], ['X-Livewire' => '1'])->assertStatus(500);
    }

    public function test_a_livewire_error_has_the_name_of_the_component(): void
    {
        $this->livewire('orders.edit-form');

        $event = $this->onlyEvent();
        self::assertSame('livewire orders.edit-form', $event['transaction']);
        self::assertSame(['component' => 'orders.edit-form'], (array) $event['contexts']['livewire']);
    }

    public function test_a_livewire_request_with_two_components_or_a_bad_name_keeps_its_route(): void
    {
        $this->livewire('one', 'two');
        $this->livewire("x\nfake");
        $this->postJson('/livewire-ab12/update', ['components' => 'text'], ['X-Livewire' => '1'])->assertStatus(500);

        foreach ($this->sentEvents() as $event) {
            self::assertSame('POST /livewire-ab12/update', $event['transaction']);
            self::assertArrayNotHasKey('livewire', $event['contexts']);
        }
        self::assertCount(3, $this->transport->events());
    }

    public function test_an_exception_as_the_message_gives_its_frames_and_no_path(): void
    {
        $refuse = static fn(string $card): RuntimeException => new RuntimeException('The card was refused in Spain');
        $error = $refuse("4111\n#1 /x(1): y(");
        $line = __LINE__ - 2;
        Log::error($error);

        $event = $this->onlyEvent();
        self::assertSame('RuntimeException: The card was refused in Spain', $event['message']['formatted']);
        $frames = $event['stacktrace']['frames'];
        self::assertSame([__FILE__, $line], [$frames[0]['abs_path'], $frames[0]['line']]);
        self::assertStringContainsString('{closure', $frames[0]['function']);
        self::assertSame(self::class . '::' . __FUNCTION__, $frames[1]['function']);
        self::assertCount(count($error->getTrace()) + 1, $frames);
        self::assertArrayNotHasKey('extra', $event);
    }

    /**
     * A person can write each of these texts in a form that the app logs.
     *
     * @return iterable<string, array{string}>
     */
    public static function forgedPlaces(): iterable
    {
        $file = __DIR__ . '/Fixtures/private.txt';
        $loaded = __FILE__;
        yield 'the file of the throw' => ["hi in {$file}:2\nStack trace:\n#0 {main}"];
        yield 'the file of a call' => ["hi in {$loaded}:2\nStack trace:\n#0 {$file}(2): f()\n#1 {main}"];
        yield 'the file of the last call' => ["hi in {$loaded}:2\nStack trace:\n#0 {$loaded}(3): f()\n#1 {$file}(2): g()\n#2 {main}"];
        yield 'another path to a loaded file' => ['hi in ' . __DIR__ . '/../tests/' . basename(__FILE__) . ":2\nStack trace:\n#0 {main}"];
        yield 'a stream wrapper on a loaded file' => ["hi in file://{$loaded}:2\nStack trace:\n#0 {main}"];
        yield 'a filter of PHP' => ["hi in php://filter/read=string.rot13/resource={$file}:2\nStack trace:\n#0 {main}"];
        yield 'a line number that is not an integer' => ["hi in {$loaded}:99999999999999999999\nStack trace:\n#0 {main}"];
        yield 'the last line number of PHP' => ["hi in {$loaded}:" . PHP_INT_MAX . "\nStack trace:\n#0 {main}"];
    }

    #[DataProvider('forgedPlaces')]
    public function test_a_text_cannot_choose_a_file_that_the_package_reads(string $input): void
    {
        Log::warning('Contact form: ' . $input);

        $event = $this->onlyEvent();
        self::assertStringStartsWith('Contact form: hi', $event['message']['formatted']);
        self::assertArrayNotHasKey('stacktrace', $event);
        self::assertStringEndsWith('{main}', $event['extra']['stack'][count($event['extra']['stack']) - 1]);
        self::assertStringNotContainsString('private note', (string) json_encode($event));
    }

    public function test_a_path_in_a_text_causes_no_file_operation(): void
    {
        $wrapper = new class {
            /** @var list<string> */
            public static array $calls = [];

            /** @var resource|null */
            public $context;

            /** @return array<string, int>|false */
            public function url_stat(string $path, int $flags): array|false
            {
                self::$calls[] = $path;

                return ['mode' => 0100644, 'size' => 1, 'mtime' => 1];
            }

            public function stream_open(string $path): bool
            {
                self::$calls[] = $path;

                return false;
            }
        };
        stream_wrapper_register('slow', $wrapper::class);
        try {
            $view = 'slow://host/' . str_repeat('a', 40) . '.php';
            Log::warning("hi in slow://host/x.php:2\nStack trace:\n#0 slow://host/b.php(1): f()\n#1 {$view}(1): g()\n#2 {main}");
            Log::warning("hi in {$view}:2\nStack trace:\n#0 {main}\n/**PATH slow://host/view ENDPATH**/");
        } finally {
            stream_wrapper_unregister('slow');
        }

        self::assertCount(2, $this->sentEvents());
        self::assertSame([], $wrapper::$calls);
    }

    public function test_a_text_does_not_show_the_cached_config(): void
    {
        $folder = sys_get_temp_dir() . '/mothtrap-' . bin2hex(random_bytes(6));
        mkdir($folder . '/bootstrap/cache', 0700, true);
        $files = [$folder . '/bootstrap/cache/config.php', $folder . '/other.php'];
        foreach ($files as $file) {
            file_put_contents($file, "<?php\nreturn ['note' => 'private note'];\n");
            require $file;
        }
        putenv('APP_CONFIG_CACHE=' . $files[1]);
        try {
            foreach ($files as $file) {
                $this->transport->batches = [];
                Log::warning("hi in {$file}:2\nStack trace:\n#0 {main}");
                self::assertStringNotContainsString('private note', (string) json_encode($this->onlyEvent()));
            }
        } finally {
            putenv('APP_CONFIG_CACHE');
            array_map(unlink(...), $files);
            array_map(rmdir(...), [$folder . '/bootstrap/cache', $folder . '/bootstrap', $folder]);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bindings(): iterable
    {
        $chain = (string) new RuntimeException('second (2)', 0, new RuntimeException('first'));
        $file = __FILE__;
        yield 'a letter' => ["Hi Ana,\n\nNext week I will call you at 55 1234 9876.\n\nBye"];
        yield 'steps' => ["Hello\n\nNext steps: pay"];
        yield 'a stack' => ["x\nStack trace:\n#0 /a.php(1): f()\n#1 {main}\n\nNext E: y"];
        yield 'the end of a stack' => ["x {main}\n\nNext E: y"];
        yield 'a stack with a place' => ["a\nStack trace:\n#0 /x.php(1): f()\n\nNext b in /tmp/y.php:3\nStack trace:\n#0 {main}"];
        yield 'a stack that ends the SQL' => ["a) in {$file}:1\nStack trace:\n#0 {main}\n\nNext E: y"];
        yield 'a stack that ends the SQL two times' => ["a) in {$file}:1\nStack trace:\n#0 {main}\n\nNext E: y (z) in {$file}:2\nStack trace:\n#0 {main}\n\nNext F: z"];
        yield 'the exception of a failed job' => [$chain];
        yield 'the database exception of a failed job' => [(string) new RuntimeException('job (2)', 0, new QueryException('mysql', 'select ?', ['hunter2'], new PDOException('gone')))];
    }

    #[DataProvider('bindings')]
    public function test_a_binding_does_not_go_out_with_a_logged_database_error(string $value): void
    {
        $query = new QueryException('mysql', 'insert into mails (body, phone, api) values (?, ?, ?)', [$value, '55 1234 9876', 'hunter2'], new PDOException('gone'));
        // The end of the SQL is not certain, so the title is always the database error.
        $wrapped = [new RuntimeException('The import failed', 0, $query), new RuntimeException('Copy: ' . $query->getMessage() . '.', 0, $query)];
        foreach ([$query, ...$wrapped] as $error) {
            $this->transport->batches = [];
            Log::error($error);
            $event = $this->onlyEvent();
            self::assertSame(QueryException::class . ': gone', $event['message']['formatted']);
            self::assertSame($error->getLine(), $event['stacktrace']['frames'][0]['line']);
            unset($event['stacktrace']);
            self::assertDoesNotMatchRegularExpression('~hunter2|1234|Ana|pay|first|second|job~', (string) json_encode($event));
        }

        // The message only, and an exception before more text of the app.
        foreach ([$query->getMessage(), 'Failed: ' . $query->getMessage() . '.', $query . ' (retry 7)'] as $text) {
            $this->transport->batches = [];
            Log::error($text);
            $event = $this->onlyEvent();
            self::assertStringEndsWith('gone', $event['message']['formatted']);
            self::assertArrayNotHasKey('stacktrace', $event);
            self::assertDoesNotMatchRegularExpression('~hunter2|1234|Ana|pay|first|second|job~', (string) json_encode($event));
        }
    }

    public function test_two_exceptions_in_one_text_have_no_arguments_in_the_title(): void
    {
        $one = "A: one in /a.php:1\nStack trace:\n#0 /a.php(3): login('hunter2')\n#1 {main}";
        Log::error($one . "\n" . str_replace('A: one', 'B: two', $one));

        $event = $this->onlyEvent();
        self::assertSame('A: one', $event['message']['formatted']);
        self::assertArrayNotHasKey('stacktrace', $event);
        self::assertSame(['#0 /a.php(3): login()', '#1 {main}', '#0 /a.php(3): login()', '#1 {main}'], $event['extra']['stack']);
    }

    public function test_a_stack_that_is_not_from_php_stays_in_the_message(): void
    {
        $text = "JS error in Safari\nStack trace:\n#0 foo (app.js:1:2)\n#1 bar\nthe end";
        Log::warning($text);

        $event = $this->onlyEvent();
        self::assertSame($text, $event['message']['formatted']);
        self::assertArrayNotHasKey('extra', $event);
    }

    public function test_a_breadcrumb_of_an_exception_text_has_no_arguments(): void
    {
        Log::debug("Retry: A: one in /a.php:1\nStack trace:\n#0 /a.php(3): login('hunter2')\n#1 {main}");
        $this->transport->batches = [];
        report(new RuntimeException('x'));

        self::assertSame('Retry: A: one', $this->onlyEvent()['breadcrumbs'][0]['message']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function longTexts(): iterable
    {
        $size = 1 << 20;
        $fill = static fn(string $text): string => str_repeat($text, intdiv($size, strlen($text)));
        $stack = "\nStack trace:\n#0 {main}";
        yield 'places' => [$fill(' in /a:1') . 'x' . $stack];
        yield 'chain' => [$fill("{main}\n\nNext a in /a:1\nStack trace:\n#0 x") . $stack];
        yield 'braces' => ["x in /a:1\nStack trace:\n#0 /a" . $fill('(1): {') . "\n#1 {main}"];
        yield 'calls' => ["x in /a:1\nStack trace:\n" . $fill("#0 /a(1): f{(\n") . '#1 {main}'];
        yield 'anonymous' => [$fill("@anonymous\0") . ' in /a:1' . $stack];
        yield 'SQL' => ['x (SQL: ' . $fill(str_repeat(') in ', 800) . $stack)];
    }

    #[DataProvider('longTexts')]
    public function test_a_long_text_costs_little_time(string $text): void
    {
        $start = hrtime(true);
        ExceptionText::read($text);

        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
    }

    public function test_a_chain_as_the_message_has_the_outer_exception_and_the_messages_of_the_others(): void
    {
        Log::error('Import: ' . new RuntimeException('The import failed', 0, new RuntimeException('middle', 0, new PDOException('gone'))) . ' (job 7)');

        $event = $this->onlyEvent();
        self::assertSame('RuntimeException: The import failed (job 7)', $event['message']['formatted']);
        self::assertSame(__LINE__ - 4, $event['stacktrace']['frames'][0]['line']);
        $place = ' in ' . __FILE__ . ':' . (__LINE__ - 5);
        self::assertSame(['RuntimeException: middle' . $place, 'Import: PDOException: gone' . $place], $event['extra']['previous']);
    }

    public function test_a_stack_text_that_the_package_cannot_read_stays_with_no_arguments(): void
    {
        Log::error("Failed\nStack trace:\n#0 /app/a.php(3): pay('hunter2')\n#2 /app/b.php(4): Shop->run(Array)\n#3 {main}");

        $event = $this->onlyEvent();
        self::assertSame('Failed', $event['message']['formatted']);
        self::assertArrayNotHasKey('stacktrace', $event);
        self::assertSame(['#0 /app/a.php(3): pay()', '#2 /app/b.php(4): Shop->run()', '#3 {main}'], $event['extra']['stack']);
    }

    public function test_an_exception_under_another_key_gives_its_frames(): void
    {
        $error = new RuntimeException('refused');
        $line = __LINE__ - 1;
        // password = 'S3CRET'
        Log::error('Payment failed', ['e' => $error, 'order' => 7]);

        $event = $this->onlyEvent();
        self::assertSame('Payment failed', $event['message']['formatted']);
        self::assertSame(7, $event['extra']['order']);
        self::assertSame($line, $event['stacktrace']['frames'][0]['line']);
        self::assertStringNotContainsString('S3CRET', (string) json_encode($event['stacktrace']['frames'][0]));
    }

    protected function withStacktrace($app): void
    {
        $this->override($app, ['mothtrap.attach_stacktrace' => true, 'mothtrap.server_name' => 'web-7']);
    }

    protected function withNoServerName($app): void
    {
        $this->override($app, ['mothtrap.server_name' => false]);
    }

    #[DefineEnvironment('withNoServerName')]
    public function test_server_name_false_sends_no_name(): void
    {
        Log::error('x');

        self::assertArrayNotHasKey('server_name', $this->onlyEvent());
    }

    public function test_the_public_values_of_an_exception_need_an_option(): void
    {
        self::assertFalse(config('mothtrap.send_exception_properties'));
        $config = (array) config('mothtrap');
        self::assertFalse(ClientFactory::options($this->app, $config)['send_exception_properties'] ?? false);
        // The core 0.6.0 does not know the option and refuses it.
        $sends = ClientFactory::options($this->app, ['send_exception_properties' => true] + $config)['send_exception_properties'] ?? false;
        self::assertSame(property_exists(Options::class, 'sendExceptionProperties'), $sends);
    }

    #[DefineEnvironment('withStacktrace')]
    public function test_the_stack_and_the_server_name_of_the_config_apply(): void
    {
        Log::error('x');
        $line = __LINE__ - 1;

        $event = $this->onlyEvent();
        self::assertSame('web-7', $event['server_name']);
        // The first frame is the log call, and not the code of the log.
        self::assertSame([__FILE__, $line], [$event['stacktrace']['frames'][0]['abs_path'], $event['stacktrace']['frames'][0]['line']]);
    }

    public function test_an_anonymous_exception_has_a_type_with_no_path(): void
    {
        report(new class ('x') extends RuntimeException {});

        self::assertSame('RuntimeException@anonymous', $this->onlyEvent()['exceptions'][0]['type']);
    }

    private string $errorLog = '';

    protected function withBrokenTransport($app): void
    {
        $this->errorLog = $file = (string) tempnam(sys_get_temp_dir(), 'mothtrap');
        $old = (string) ini_set('error_log', $file);
        $this->beforeApplicationDestroyed(static function () use ($file, $old): void {
            ini_set('error_log', $old);
            unlink($file);
        });
        $app->booting(static function () use ($app): void {
            $app->offsetUnset(TransportInterface::class);
            $app->bind(TransportInterface::class, static fn() => throw new RuntimeException('no transport'));
        });
    }

    #[DefineEnvironment('withBrokenTransport')]
    public function test_an_error_that_is_not_in_the_config_has_its_own_log_line(): void
    {
        // The package writes the line one time, when the app starts.
        $log = (string) file_get_contents($this->errorLog);

        self::assertStringContainsString('The SDK failed to start', $log);
        self::assertStringNotContainsString('config/mothtrap.php', $log);
    }
}
