<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Mothtrap\Laravel\Facades\Mothtrap;
use RuntimeException;

final class FirstJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        Mothtrap::addBreadcrumb('first-job-crumb', 'app');
        Mothtrap::configureScope(static fn($scope) => $scope->setTag('first_job_tag', 'yes'));

        throw new RuntimeException('FirstJob failed');
    }
}
