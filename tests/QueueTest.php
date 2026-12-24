<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Mothtrap\Laravel\Tests\Fixtures\FirstJob;
use Mothtrap\Laravel\Tests\Fixtures\PassingJob;
use Mothtrap\Laravel\Tests\Fixtures\SecondJob;

final class QueueTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
        $app['config']->set('queue.failed.driver', 'null');
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('jobs', static function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }

    public function test_each_failed_job_has_its_context_and_no_breadcrumb_of_the_job_before(): void
    {
        dispatch(new FirstJob());
        dispatch(new SecondJob());
        // The worker stops above its memory limit, and the test process can use more than 128 MB.
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--tries' => 1, '--memory' => 1024])->run();

        // The worker sends without a manual flush.
        $events = $this->transport->events();
        self::assertCount(2, $events);
        [$first, $second] = $events;

        self::assertSame(FirstJob::class, $first['transaction']);
        self::assertSame(FirstJob::class, $first['contexts']['job']['name']);
        self::assertSame('default', $first['contexts']['job']['queue']);
        self::assertSame('database', $first['contexts']['job']['connection']);
        self::assertSame(1, $first['contexts']['job']['attempts']);
        self::assertSame(1, $first['contexts']['job']['max_tries']);
        self::assertContains('first-job-crumb', array_column($first['breadcrumbs'], 'message'));
        self::assertSame('yes', $first['tags']['first_job_tag']);

        self::assertSame(SecondJob::class, $second['transaction']);
        self::assertNotContains('first-job-crumb', array_column($second['breadcrumbs'] ?? [], 'message'));
        self::assertArrayNotHasKey('first_job_tag', $second['tags'] ?? []);
        self::assertSame('SecondJob failed', $second['exceptions'][0]['message']);
    }

    public function test_a_passing_job_has_its_context_and_the_scope_ends_after_it(): void
    {
        dispatch(new PassingJob());
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--memory' => 1024])->run();
        $this->client()->captureMessage('after the worker');
        $events = $this->sentEvents();

        self::assertSame(PassingJob::class, $events[0]['contexts']['job']['name']);
        self::assertArrayNotHasKey('job', $events[1]['contexts']);
    }
}
