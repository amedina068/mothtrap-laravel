<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests\Fixtures;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A job middleware that logs in the same user object for each job.
 */
final class ActsAs
{
    public static ?Authenticatable $user = null;

    public function handle(object $job, Closure $next): mixed
    {
        if (self::$user !== null) {
            auth()->setUser(self::$user);
        }

        return $next($job);
    }
}
