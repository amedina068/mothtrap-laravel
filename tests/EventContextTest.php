<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Mothtrap\Laravel\Integrations\SqlText;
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
            'sql' => 'select * from "users" where "email" = ? and name = ? and "id" in (?, ...)',
        ], (array) $event['contexts']['database']);
        self::assertSame(['The report failed.', 'SQLSTATE[HY000]: General error: 1 no such table: users'], array_values(array_unique(array_column($event['exceptions'], 'message'))));
        unset($event['exceptions']);
        self::assertStringNotContainsString('Secret', (string) json_encode($event));
        self::assertStringNotContainsString('ana@', (string) json_encode($event));
    }

    /**
     * @return iterable<array{string, bool, string}>
     */
    public static function queries(): iterable
    {
        yield ['select * from `t1` where `a2` = ? limit 10', true, 'select * from `t1` where `a2` = ? limit ?'];
        yield ["update t set a = 'it''s', b = 'x\\'y', c = 1.5", true, 'update t set a = ?, b = ?, c = ?'];
        yield ['select * from t where a = "secret" and b = 2', true, 'select * from t where a = ? and b = ?'];
        yield ['select "Name", "col 2" from "t" where "id" = $1', false, 'select "Name", "col 2" from "t" where "id" = $1'];
        yield ["select 'a cut text", false, 'select ?'];
        // Only MySQL reads "\\" as an escape in a normal text.
        yield ["select * from t where a = 'x\\' and b = 'secret'", false, 'select * from t where a = ? and b = ?'];
        yield ["select * from t where a = E'x\\' secret' and b = 1", false, 'select * from t where a = ? and b = ?'];
        yield ['select $$secret$$, $a$it is $$ secret$a$, "it\'s" from t where h = 0xAB12', false, 'select ?, ..., "it\'s" from t where h = ?'];
        yield ['insert into t (a, b) values (?, ?), (?, ?)', false, 'insert into t (a, b) values (?, ...), (?, ...)'];
    }

    #[DataProvider('queries')]
    public function test_the_sql_has_no_values(string $sql, bool $mysql, string $expected): void
    {
        self::assertSame($expected, SqlText::withoutValues($sql, $mysql));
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

    public function test_an_exception_as_the_message_goes_out_without_its_trace(): void
    {
        $error = new RuntimeException('The card was refused');
        Log::error($error);

        $message = $this->onlyEvent()['message']['formatted'];
        self::assertStringStartsWith('RuntimeException: The card was refused in ', $message);
        self::assertStringNotContainsString('#0', $message);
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

    public function test_a_command_error_with_no_terminal_makes_an_event(): void
    {
        try {
            Artisan::call('no:such-command');
        } catch (\Throwable $error) {
            report($error);
        }

        self::assertStringContainsString('no:such-command', $this->onlyEvent()['exceptions'][0]['message']);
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
