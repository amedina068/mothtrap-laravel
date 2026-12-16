<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Rustybar\Laravel\Facades\Rustybar;

final class FirstJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        Rustybar::addBreadcrumb('first-job-crumb', 'app');
        Rustybar::configureScope(static fn($scope) => $scope->setTag('first_job_tag', 'yes'));

        throw new RuntimeException('FirstJob failed');
    }
}
