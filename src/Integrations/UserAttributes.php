<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Reads the attributes of the logged-in user with no query. An event can come
 * from a database that does not answer, and a query costs time.
 */
final class UserAttributes
{
    /** @var WeakMap<Connection, true> The connections that refuse a query of an accessor. */
    private WeakMap $guarded;

    private bool $isReading = false;

    public function __construct()
    {
        $this->guarded = new WeakMap();
    }

    /**
     * Null when the user has no such attribute, when the query did not load
     * it, and when its accessor throws or makes a query.
     */
    public function get(Authenticatable $user, string $name): mixed
    {
        try {
            if (! $user instanceof Model) {
                return $user->{$name} ?? null;
            }
            if ($user->hasAnyGetMutator($name)) {
                return $this->withNoQuery(static fn(): mixed => $user->getAttribute($name));
            }

            // Another name can be a relation, and getAttribute() loads it. For
            // a strict model, getAttribute() throws.
            return array_key_exists($name, $user->getAttributes()) ? $user->getAttribute($name) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  callable(): mixed  $read
     */
    private function withNoQuery(callable $read): mixed
    {
        $manager = Model::getConnectionResolver();
        foreach ($manager instanceof DatabaseManager ? $manager->getConnections() : [] as $connection) {
            if (! isset($this->guarded[$connection])) {
                // Laravel calls it before it sends a query, and has no method
                // to remove it. It does nothing while the app runs.
                $connection->beforeExecuting(function (): void {
                    if ($this->isReading) {
                        throw new RuntimeException('The accessor of a user field makes a query.');
                    }
                });
                $this->guarded[$connection] = true;
            }
        }
        $this->isReading = true;
        try {
            return $read();
        } finally {
            $this->isReading = false;
        }
    }
}
