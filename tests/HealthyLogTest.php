<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mothtrap\Laravel\Logging\MothtrapLogHandler;
use Mothtrap\Laravel\Tests\Fixtures\Invoice;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * A log line of the app runs no query, loads no relation, moves no cursor and
 * throws nothing, whatever is in its context.
 */
final class HealthyLogTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('database.default', 'testing');
    }

    protected function defineDatabaseMigrations(): void
    {
        Invoice::fill20();
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading(false);
        parent::tearDown();
    }

    protected function turnedOff($app): void
    {
        $this->override($app, ['mothtrap.enabled' => 'false']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function levels(): iterable
    {
        yield 'a breadcrumb' => ['debug'];
        yield 'an event' => ['warning'];
    }

    private function logModels(string $level): void
    {
        $invoices = Invoice::all();
        $read = 0;
        $cursor = Invoice::query()->cursor()->map(static function (Invoice $invoice) use (&$read): Invoice {
            $read++;

            return $invoice;
        });
        DB::enableQueryLog();
        Log::log($level, 'Invoices {invoices}', [
            'invoices' => $invoices,
            'model' => $invoices[0],
            'page' => new LengthAwarePaginator($invoices, 20, 20),
            'cursor' => $cursor,
        ]);

        self::assertSame([], DB::getQueryLog());
        self::assertSame(0, $read);
        foreach ($invoices as $invoice) {
            self::assertFalse($invoice->relationLoaded('parts'));
        }
    }

    #[DataProvider('levels')]
    public function test_models_in_a_log_line_run_no_query(string $level): void
    {
        $this->logModels($level);
        Log::warning('next');
        $events = $this->sentEvents();
        $data = $level === 'debug' ? $events[0]['breadcrumbs'][0]['data'] : $events[0]['extra'];

        self::assertCount(20, $data['invoices']);
        self::assertSame(['__class' => Invoice::class, 'parent_id' => null, 'id' => 1], array_replace(['__class' => '', 'parent_id' => null], (array) $data['model']));
        self::assertCount(20, $data['page']);
        self::assertIsString($data['cursor']);
    }

    #[DataProvider('levels')]
    public function test_a_strict_model_in_a_log_line_does_not_throw(string $level): void
    {
        Model::preventLazyLoading();

        $this->logModels($level);
    }

    #[DefineEnvironment('turnedOff')]
    #[DataProvider('levels')]
    public function test_the_channel_of_an_sdk_that_is_off_reads_no_context(string $level): void
    {
        Model::preventLazyLoading();

        $this->logModels($level);
        self::assertSame([], $this->sentEvents());
    }

    public function test_the_channel_does_not_read_a_large_context_during_a_pause(): void
    {
        $this->client()->state()->startPause(cause: 'no answer');
        self::assertNotNull($this->client()->state()->waitFor('event'));
        $rows = array_fill(0, 300, array_fill(0, 300, str_repeat('x', 900)));
        $before = memory_get_usage();
        memory_reset_peak_usage();
        Log::channel('mothtrap')->warning('The import failed', $rows);

        // A breadcrumb copies 2,500 values at most. The full text needs 159 MB.
        self::assertLessThan(4 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function test_the_processors_and_the_bubble_option_of_the_channel_work(): void
    {
        $handler = new MothtrapLogHandler($this->client(), 'warning', false);
        $handler->pushProcessor(static function (\Monolog\LogRecord $record): \Monolog\LogRecord {
            $record->extra['server'] = 'web-1';

            return $record;
        });
        $logger = new \Monolog\Logger('app', [$handler]);
        $logger->warning('With a processor', ['order' => 7]);

        self::assertSame(['server' => 'web-1', 'order' => 7], $this->onlyEvent()['extra']);
        $record = new \Monolog\LogRecord(new \DateTimeImmutable(), 'app', \Monolog\Level::Warning, 'x');
        self::assertTrue($handler->handle($record));
        self::assertFalse((new MothtrapLogHandler($this->client(), 'warning', true))->handle($record));
        self::assertFalse($handler->handle($record->with(level: \Monolog\Level::Info)));

        $handler->pushProcessor(static fn(): never => throw new RuntimeException('the processor of the app'));
        $this->expectExceptionMessage('the processor of the app');
        $logger->warning('x');
    }
}
