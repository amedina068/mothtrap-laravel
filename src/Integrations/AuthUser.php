<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Container\Container;
use Throwable;
use WeakReference;

/**
 * Reads the user that the app already loaded. An event never loads the user: the
 * query can be slow, and it can fail again for the same reason as the query
 * that made the event.
 *
 * Laravel keeps the user of the guard between two jobs of a worker, two
 * scheduled tasks and two messages of a daemon. So this class remembers the
 * user of the work that ended, and the next work does not get this user.
 */
final class AuthUser
{
    private ?Container $app = null;

    /** @var WeakReference<Authenticatable>|null */
    private ?WeakReference $before = null;

    /** @var WeakReference<Authenticatable>|null */
    private ?WeakReference $ended = null;

    public function connect(Container $app): void
    {
        $this->app = $app;
    }

    /**
     * The user, or the id of the session when the app did not load the user.
     * Null for a guest, and for a user of the work that ended.
     */
    public function current(): Authenticatable|int|string|null
    {
        $guard = $this->guard();
        $user = self::userOf($guard);
        if ($user !== null) {
            return $user === $this->ended?->get() ? null : $user;
        }
        if ($guard instanceof SessionGuard && $guard->getSession()->isStarted()) {
            $id = $guard->getSession()->get($guard->getName());

            return is_int($id) || is_string($id) ? $id : null;
        }

        return null;
    }

    /**
     * Loads the user. Only a call of the app can do this, and never an event.
     */
    public function load(): void
    {
        try {
            if ($this->app !== null && $this->app->bound('auth')) {
                $this->app->make('auth')->guard()->user();
            }
        } catch (Throwable) {
            // The app has no guard, or the database does not answer. The id of
            // the session can still be there.
        }
    }

    /**
     * A job of a worker or a scheduled task starts.
     */
    public function startWork(): void
    {
        $user = $this->loadedUser();
        $this->before = $user === null ? null : WeakReference::create($user);
    }

    /**
     * The job or the task ends. A user that was there before it stays, for
     * example a user that the app sets when the worker starts.
     */
    public function endWork(): void
    {
        $user = $this->loadedUser();
        if ($user !== null && $user !== $this->before?->get()) {
            $this->ended = WeakReference::create($user);
        }
    }

    /**
     * Forgets the user of all the work before this call.
     */
    public function forget(): void
    {
        $this->before = null;
        $this->endWork();
    }

    /**
     * A guard of the app can throw. The next job must still start.
     */
    private function loadedUser(): ?Authenticatable
    {
        try {
            return self::userOf($this->guard());
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The guard, when the app used one. This method starts no guard for an app
     * that did not use the auth.
     */
    private function guard(): ?Guard
    {
        if ($this->app === null || ! $this->app->resolved('auth')) {
            return null;
        }
        $auth = $this->app->make('auth');

        return $auth->hasResolvedGuards() ? $auth->guard() : null;
    }

    private static function userOf(?Guard $guard): ?Authenticatable
    {
        return $guard !== null && $guard->hasUser() ? $guard->user() : null;
    }
}
