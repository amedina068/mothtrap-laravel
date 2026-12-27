<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\ConnectionEstablished;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Reads the attributes of the logged-in user with no query. An event can come
 * from a database that does not answer, and a query costs time. The code of
 * the app that runs here, for example an accessor or a cast, can make a query.
 * So each connection refuses its queries during the read.
 */
final class UserAttributes
{
    private ?Container $app = null;

    /** @var WeakMap<Connection, true> The connections with the guard. */
    private WeakMap $guarded;

    private bool $isListening = false;

    private bool $isReading = false;

    public function __construct()
    {
        $this->guarded = new WeakMap();
    }

    public function connect(Container $app): void
    {
        $this->app = $app;
    }

    /**
     * Null when the user has no such attribute, when the query did not load
     * it, and when the code of the app throws or makes a query.
     */
    public function get(Authenticatable $user, string $name): mixed
    {
        // A log line in an accessor makes an event, and this event reads the
        // user too. So the end of the inner read must not open the guard.
        $wasReading = $this->isReading;
        try {
            $this->guardConnections();
            $this->isReading = true;
            // Another name of a model can be a relation, and getAttribute()
            // loads it. For a strict model, getAttribute() throws.
            if ($user instanceof Model) {
                return $user->hasAnyGetMutator($name) || array_key_exists($name, $user->getAttributes()) ? $user->getAttribute($name) : null;
            }

            return $user->{$name} ?? null;
        } catch (Throwable) {
            return null;
        } finally {
            $this->isReading = $wasReading;
        }
    }

    private function guardConnections(): void
    {
        $manager = Model::getConnectionResolver();
        foreach ($manager instanceof DatabaseManager ? $manager->getConnections() : [] as $connection) {
            $this->guard($connection);
        }
        // The code of the app can open a connection during the read.
        if (! $this->isListening && $this->app !== null) {
            $this->isListening = true;
            $this->app->make('events')->listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
                $this->guard($event->connection);
            });
        }
    }

    private function guard(Connection $connection): void
    {
        if (isset($this->guarded[$connection])) {
            return;
        }
        // Laravel calls it before it sends a query, and has no method to
        // remove it. It does nothing while the app runs.
        $connection->beforeExecuting(function (): void {
            if ($this->isReading) {
                throw new RuntimeException('The code of a user field makes a query.');
            }
        });
        $this->guarded[$connection] = true;
    }
}
