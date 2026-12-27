<?php

declare(strict_types=1);

namespace Mothtrap\Laravel;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Mothtrap\Client;
use Mothtrap\Laravel\Integrations\EventUser;
use Mothtrap\Laravel\Integrations\FailureScopes;

/**
 * The object behind the Mothtrap facade. It forwards each call to the client
 * and keeps the user resolver.
 *
 * @mixin Client
 */
final class MothtrapManager
{
    private readonly FailureScopes $failures;

    private readonly EventUser $user;

    public function __construct(private readonly Client $client)
    {
        $this->failures = new FailureScopes($client);
        $this->user = new EventUser($client);
    }

    public function client(): Client
    {
        return $this->client;
    }

    /**
     * @internal
     */
    public function failures(): FailureScopes
    {
        return $this->failures;
    }

    /**
     * @internal
     */
    public function eventUser(): EventUser
    {
        return $this->user;
    }

    /**
     * Sets the user of the next events. Each field that you give goes out, for
     * example ['id' => 7, 'email' => $email, 'plan' => 'pro']. Passwords,
     * tokens and other credentials become [Filtered].
     *
     * @param  array<string, mixed>|object|null  $user  An object, for example a model, gives only its id. null removes the user.
     */
    public function setUser(array|object|null $user): void
    {
        $this->client->getScope()->setUser($user);
    }

    /**
     * Goes back to the base scope with no data. A daemon calls it at the start
     * of each message, so an event has no data of the message before it. An
     * event has the logged-in user only after the app logs it in again.
     */
    public function reset(): void
    {
        $this->client->reset();
        $this->failures->forget();
        $this->user->auth()->reset();
    }

    /**
     * Chooses the fields of the logged-in user in code. When a list of
     * attributes is sufficient, use the key "user" of the log channel. This
     * callback wins over the list. The callback gets the user that
     * the app loaded. Each field that it returns goes out, for example
     * ['id' => $user->id, 'email' => $user->email]. With null, the event has no
     * user. If the callback throws, the event has only the id of the user.
     *
     * @param  callable(Authenticatable): (array<string, mixed>|object|null)  $resolver
     */
    public function resolveUserUsing(callable $resolver): void
    {
        $this->user->resolveUsing(Closure::fromCallable($resolver));
    }

    /**
     * The user that the events of this moment have, or null with no user. A page
     * can give it to the browser SDK, so the app chooses the fields one time.
     * Do not write it into a page that a cache keeps for all the users.
     *
     * If the app did not load the logged-in user, this method loads it. It does
     * not give the IP address of the request.
     *
     * @return array<string, mixed>|null
     */
    public function currentUser(): ?array
    {
        return $this->user->current();
    }

    /**
     * @param  array<mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->client->{$method}(...$arguments);
    }
}
