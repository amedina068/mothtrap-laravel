<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Rustybar\Laravel\Facades\Rustybar;

final class PassingJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Rustybar::captureMessage('A message from a passing job');
    }
}
