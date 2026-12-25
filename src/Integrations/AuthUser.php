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
    private ?Container $app = null;

    /**
     * The user that was there before the work that runs. It stays after the end
     * of this work, for example a user that the app sets when the worker starts.
     *
     * @var WeakReference<Authenticatable>|null
     */
    private ?WeakReference $before = null;

    /**
     * The user of the first call of reset() in this work.
     *
     * @var WeakReference<Authenticatable>|null
     */
    private ?WeakReference $atReset = null;

    private bool $hasReset = false;

    /**
     * The guard keeps the user after the work of this user ends. No event has
     * this user until the app logs it in again.
     *
     * @var WeakReference<Authenticatable>|null
     */
    private ?WeakReference $ended = null;

    /**
     * The user before the next job, or null when no job comes next.
     *
     * @var array{user: WeakReference<Authenticatable>|null, isSearch: bool}|null
     */
    private ?array $next = null;

    private bool $isListening = false;

    /** @var list<array{WeakReference<Authenticatable>|null, WeakReference<Authenticatable>|null, bool}> The state of the work around the work that runs. */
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
        if ($isSearch || $this->next === null || ! $this->next['isSearch']) {
            $this->next = ['user' => $this->reference(), 'isSearch' => $isSearch];
        }
    }

    /**
     * A sync job is a part of the work that started it.
     */
    public function startSyncJob(): void
    {
        $this->next = null;
    }

    /**
     * A job of a worker or a scheduled task starts.
     */
    public function startWork(): void
    {
        $this->outer[] = [$this->before, $this->atReset, $this->hasReset];
        $this->before = $this->next === null ? $this->reference() : $this->next['user'];
        $this->next = $this->atReset = null;
        $this->hasReset = false;
    }

    /**
     * The job or the task ends. A user that was there before it stays.
     */
    public function endWork(): void
    {
        $this->endUser($this->before);
        [$this->before, $this->atReset, $this->hasReset] = array_pop($this->outer) ?? [null, null, false];
    }

    /**
     * The app calls reset() before each message. The user of the first call is
     * not the user of a message, for example the service user of a daemon. A
     * web request has one user, and this user is still logged in.
     */
    public function reset(): void
    {
        if (! $this->hasReset) {
            $this->atReset = $this->reference();
            $this->hasReset = true;
        } elseif (! $this->app instanceof Application || $this->app->runningInConsole()) {
            $this->endUser($this->atReset);
        }
    }

    /**
     * Forgets the user of all the work before this call.
     */
    public function forget(): void
    {
        $this->before = $this->atReset = $this->next = null;
        $this->hasReset = false;
        $this->outer = [];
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
            if ($event->user === $this->ended?->get()) {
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
