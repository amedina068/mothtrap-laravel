<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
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
    private const MAX_NEXT = 100;

    private ?Container $app = null;

    /**
     * The user that was there before the work that runs. It stays after the end
     * of this work, for example a user that the app sets when the worker starts.
     *
     * @var WeakReference<Authenticatable>|null
     */
    private ?WeakReference $before = null;

    /**
     * The guard keeps the user after the work of this user ends. No event has
     * this user until the app logs it in again.
     *
     * @var WeakReference<Authenticatable>|null
     */
    private ?WeakReference $ended = null;

    /**
     * True when another user logged in after the work of the ended user. The
     * app can then put back the user that it found in the guard.
     */
    private bool $hasOtherUser = false;

    /**
     * The user before each job that starts now. A callback of the Context can
     * start a sync job, so the list can have more than one user.
     *
     * @var list<WeakReference<Authenticatable>|null>
     */
    private array $next = [];

    /** True when the first user of the list is from the search of a worker. */
    private bool $isSearch = false;

    private bool $isListening = false;

    /** @var list<WeakReference<Authenticatable>|null> The value of $before for each job or task around the work that runs. */
    private array $outer = [];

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
     * Remembers the user before the next job. When the job starts, Laravel
     * restores its Context, and a callback of the app can then log in the user
     * of the job.
     *
     * @param  bool  $isSearch  True when the worker looks for a job. False when Laravel restores a Context, because not each runner looks for a job with an event.
     */
    public function beforeJob(bool $isSearch): void
    {
        // An app can restore a Context with no job, so the list has a limit.
        if ($isSearch || count($this->next) >= self::MAX_NEXT) {
            $this->next = [];
            $this->isSearch = $isSearch;
        }
        $this->next[] = $this->reference();
        if ($isSearch && $this->outer === []) {
            $this->hasOtherUser = false;
        }
    }

    /**
     * A sync job is a part of the work that started it.
     */
    public function startSyncJob(): void
    {
        if (count($this->next) > ($this->isSearch ? 1 : 0)) {
            array_pop($this->next);
        }
    }

    /**
     * A job of a worker or a scheduled task starts.
     */
    public function startWork(): void
    {
        $this->outer[] = $this->before;
        if ($this->next === []) {
            $this->before = $this->reference();
        } else {
            $this->before = $this->next[$this->isSearch ? 0 : count($this->next) - 1];
        }
        $this->next = [];
        $this->isSearch = false;
    }

    /**
     * The job or the task ends. A user that was there before it stays.
     */
    public function endWork(): void
    {
        $this->endUser($this->before);
        $this->before = array_pop($this->outer);
        // A worker in this work can leave the user of its last search.
        $this->next = [];
        $this->isSearch = false;
        // The work around it continues, and it can have another user.
        $this->hasOtherUser = $this->outer !== [];
    }

    /**
     * A daemon calls reset() before each message. The user can be from the
     * message before it, so no event has this user until the app logs it in
     * again. A web request has one user, and this user is still logged in.
     */
    public function reset(): void
    {
        if (! $this->app instanceof Application || $this->app->runningInConsole()) {
            $this->endUser($this->before);
        }
    }

    /**
     * Forgets the user of all the work before this call.
     */
    public function forget(): void
    {
        $this->before = null;
        $this->next = $this->outer = [];
        $this->isSearch = false;
        $this->endUser(null);
    }

    /**
     * @param  WeakReference<Authenticatable>|null  $kept
     */
    private function endUser(?WeakReference $kept): void
    {
        $user = $this->loadedUser();
        if ($user !== null && $user !== $kept?->get()) {
            $this->ended = WeakReference::create($user);
            $this->listen();
        }
        $this->hasOtherUser = false;
    }

    /**
     * The app can use one user object for more than one job or message. Then
     * the event of the guard is the only sign that the app logged it in again.
     */
    private function listen(): void
    {
        if ($this->isListening || $this->app === null) {
            return;
        }
        $this->isListening = true;
        $this->app->make('events')->listen(Authenticated::class, function (Authenticated $event): void {
            if ($event->user !== $this->ended?->get()) {
                $this->hasOtherUser = true;
            } elseif (! $this->hasOtherUser) {
                $this->ended = null;
            }
        });
    }

    /**
     * The user of this moment. Null with no user, and for a user that ended.
     *
     * @return WeakReference<Authenticatable>|null
     */
    private function reference(): ?WeakReference
    {
        $user = $this->loadedUser();

        return $user === null || $user === $this->ended?->get() ? null : WeakReference::create($user);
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
