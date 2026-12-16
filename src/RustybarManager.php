<?php

declare(strict_types=1);

namespace Rustybar\Laravel;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Rustybar\Client;

/**
 * The object behind the Rustybar facade. It forwards each call to the client
 * and keeps the user resolver.
 *
 * @mixin Client
 */
final class RustybarManager
{
    /** @var (Closure(Authenticatable): (array<string, mixed>|null))|null */
    private ?Closure $userResolver = null;

    public function __construct(private readonly Client $client) {}

    public function client(): Client
    {
        return $this->client;
    }

    /**
     * Replaces the default user resolver. The callback gets the user of
     * Auth::user() and returns the user fields, for example
     * ['id' => $user->id, 'email' => $user->email]. The options still decide
     * which fields leave the app.
     *
     * @param  callable(Authenticatable): (array<string, mixed>|null)  $resolver
     */
    public function resolveUserUsing(callable $resolver): void
    {
        $this->userResolver = Closure::fromCallable($resolver);
    }

    /**
     * @return (Closure(Authenticatable): (array<string, mixed>|null))|null
     */
    public function userResolver(): ?Closure
    {
        return $this->userResolver;
    }

    /**
     * @param  array<mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->client->{$method}(...$arguments);
    }
}
