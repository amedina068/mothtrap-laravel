<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Mothtrap\Laravel\Facades\Mothtrap;

final class PassingJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Mothtrap::captureMessage('A message from a passing job');
    }
}
