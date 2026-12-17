<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Tests\Fixtures;

use Illuminate\Support\Facades\Log;

/**
 * A before_send hook that logs to the default stack, which has the rustybar
 * channel. Audit P10: this must not recurse.
 */
final class LoggingBeforeSend
{
    public static int $calls = 0;

    /**
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    public function __invoke(array $event): array
    {
        self::$calls++;
        if (self::$calls < 5) {
            Log::error('logged from before_send');
        }

        return $event;
    }
}
