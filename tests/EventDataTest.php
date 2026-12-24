<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use JsonSerializable;
use Mothtrap\Scope;
use PDOException;
use Stringable;

/**
 * The free-form data of an event: the log context, extra, the contexts, the
 * tags and the breadcrumbs. The app can put any value in them, for example
 * 50,000 rows or an exception with SQL in its message.
 */
final class EventDataTest extends TestCase
{
    private static function queryException(): QueryException
    {
        return new QueryException('mysql', 'update users set token = ? where id = ?', ['secret-value', 7], new PDOException('SQLSTATE[40001]: Deadlock found'));
    }

    /**
     * @param  list<array<mixed>>  $events
     */
    private static function assertNoSql(array $events): void
    {
        // The source lines of this file have the SQL, so leave them out.
        foreach ($events as $index => $event) {
            unset($events[$index]['exceptions']);
        }
        $text = (string) json_encode($events);
        self::assertStringContainsString('SQLSTATE[40001]: Deadlock found', $text);
        self::assertStringNotContainsString('secret-value', $text);
        self::assertStringNotContainsString('update users', $text);
    }

    public function test_a_very_large_log_context_needs_little_memory(): void
    {
        $rows = [];
        for ($n = 0; $n < 50_000; $n++) {
            $rows[] = ['id' => $n, 'name' => 'row ' . $n];
        }
        Log::error('warm up', ['rows' => [['id' => 1]]]);
        $before = memory_get_usage();
        memory_reset_peak_usage();
        Log::error('The import failed', ['rows' => $rows, 'reason' => self::queryException()->getMessage()]);
        Log::error('The import failed', $rows);
        $this->client()->configureScope(static fn(Scope $scope) => $scope->setContext('import', ['rows' => $rows]));
        Log::error('The import failed');
        $needed = memory_get_peak_usage() - $before;

        self::assertLessThan(4 * 1024 * 1024, $needed);
        $events = $this->sentEvents();
        self::assertSame('[49902 more items]', end($events[1]['extra']['rows']));
        self::assertSame('SQLSTATE[40001]: Deadlock found', $events[1]['extra']['reason']);
        self::assertSame('[49900 more items]', ((array) $events[2]['extra'])[100]);
        self::assertSame('[49900 more items]', $events[3]['contexts']['import']['rows'][100]);
    }

    public function test_an_object_with_the_sql_in_its_text_goes_out_without_the_sql(): void
    {
        $error = self::queryException();
        $json = new class ($error->getMessage()) implements JsonSerializable {
            public function __construct(private readonly string $text) {}

            public function jsonSerialize(): array
            {
                return ['reason' => $this->text];
            }
        };
        $public = new class ($error->getMessage()) implements Stringable {
            public function __construct(public string $text) {}

            public function __toString(): string
            {
                return $this->text;
            }
        };
        Log::error('With objects', ['error' => $error, 'json' => $json, 'public' => $public, 'deep' => ['list' => [$error]]]);
        Log::error('With a placeholder: {error} {public}', ['error' => $error, 'public' => $public]);
        $this->client()->configureScope(static fn(Scope $scope) => $scope
            ->setExtra('error', $error)
            ->setContext('import', ['error' => $error, 'json' => $json])
            ->setUser(['id' => 1, 'data' => ['error' => $error]])
            ->setTag('reason', $error->getMessage())
            ->setTransaction($error->getMessage())
            ->setFingerprint([$error->getMessage()]));
        $this->client()->addBreadcrumb('A step', 'app', 'default', data: ['error' => $error, 'json' => $json]);
        Log::error('last');

        $events = $this->sentEvents();
        self::assertNoSql($events);
        self::assertSame(QueryException::class . ': SQLSTATE[40001]: Deadlock found', $events[0]['extra']['error']);
        self::assertSame(['reason' => 'SQLSTATE[40001]: Deadlock found'], $events[0]['extra']['json']);
        self::assertSame('SQLSTATE[40001]: Deadlock found', $events[2]['tags']['reason']);
        self::assertSame(QueryException::class . ': SQLSTATE[40001]: Deadlock found', $events[2]['contexts']['import']['error']);
    }

    public function test_the_limits_of_the_data_do_not_change(): void
    {
        $data = ['deep' => [[[[[['too deep']]]]]], 'list' => range(1, 100), 'long' => range(1, 130), 'text' => str_repeat('x', 2000)];
        $this->client()->configureScope(static fn(Scope $scope) => $scope->setContext('import', $data));
        Log::error('plain', $data);
        $this->client()->configureScope(static fn(Scope $scope) => $scope->setContext('import', ['error' => self::queryException()] + array_diff_key($data, ['list' => 1])));
        Log::error('with an object', $data + ['error' => self::queryException(), 'objects' => array_fill(0, 130, new \ArrayObject())]);

        [$plain, $object] = $this->sentEvents();
        foreach ([$plain, $object] as $event) {
            self::assertSame([[[['[Truncated]']]]], $event['extra']['deep'], 'extra has 5 levels.');
            self::assertSame([[['[Truncated]']]], $event['contexts']['import']['deep'], 'A context has 4 levels.');
            self::assertSame(1024, strlen($event['extra']['text']));
        }
        self::assertSame(range(1, 100), $plain['extra']['list']);
        self::assertSame(range(1, 100), $plain['contexts']['import']['list']);
        self::assertSame('[30 more items]', $plain['contexts']['import']['long'][100]);
        self::assertSame('[32 more items]', $object['contexts']['import']['long'][98]);
        self::assertStringEndsWith(' more items]', end($object['extra']['objects']));
        self::assertSame(130, count($object['extra']['objects']) - 1 + (int) substr(end($object['extra']['objects']), 1));
    }

    public function test_the_code_of_an_object_runs_one_time_for_each_copy(): void
    {
        $object = new class implements JsonSerializable {
            public int $calls = 0;

            public function jsonSerialize(): array
            {
                return ['calls' => ++$this->calls];
            }
        };
        $this->client()->captureMessage('With an object', fields: ['extra' => ['object' => $object]]);

        self::assertSame(1, $object->calls);
    }
}
