<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Mothtrap\Client;
use Mothtrap\Event\RequestCollector;
use Mothtrap\FoundUser;
use Mothtrap\Scrubber;
use Mothtrap\UserFields;
use Throwable;

/**
 * Finds the user of an event. The order is: the user that the app set, the
 * callback of resolveUserUsing(), the list of fields in the config, and then
 * the user that the package finds.
 */
final class EventUser
{
    /** @var (Closure(Authenticatable): mixed)|null */
    private ?Closure $resolver = null;

    private ?Container $app = null;

    private ?Scrubber $scrubber = null;

    private readonly AuthUser $auth;

    private readonly UserAttributes $attributes;

    public function __construct(private readonly Client $client)
    {
        $this->auth = new AuthUser();
        $this->attributes = new UserAttributes();
    }

    public function connect(Container $app): void
    {
        $this->app = $app;
        $this->auth->connect($app);
        $this->attributes->connect($app);
    }

    public function auth(): AuthUser
    {
        return $this->auth;
    }

    /**
     * @param  Closure(Authenticatable): mixed  $resolver
     */
    public function resolveUsing(Closure $resolver): void
    {
        $this->resolver = $resolver;
    }

    public function hasResolver(): bool
    {
        return $this->resolver !== null;
    }

    /**
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    public function addTo(array $event): array
    {
        // With null, the app removed the user.
        if (array_key_exists('user', $event) && ($event['user'] === null || (is_array($event['user']) && isset($event['user']['id'])))) {
            return $event;
        }
        $user = $this->auth->current();
        if (! $user instanceof Authenticatable) {
            // A resolver needs the full user, and it can refuse to give the id.
            return $this->resolver !== null ? $event : (new FoundUser($user))->addTo($event, $this->client->options);
        }
        $given = $this->resolver !== null ? $this->resolve($this->resolver, $user) : $this->listed($user) ?? $this->found($user);
        if ($given instanceof FoundUser) {
            return $given->addTo($event, $this->client->options);
        }
        if (is_array($event['user'] ?? null)) {
            $event['user'] += $given ?? [];
        } else {
            $event['user'] = $given;
        }

        return $event;
    }

    /**
     * The user that an event of this moment has, or null.
     *
     * @return array<string, mixed>|null
     */
    public function current(): ?array
    {
        try {
            $event = $this->client->getScope()->applyTo([]);
            if (! is_array($event['user'] ?? null) || ! isset($event['user']['id'])) {
                $this->auth->load();
            }
            $user = $this->addTo($event)['user'] ?? null;
            $fields = is_array($user) ? (new UserFields($this->scrubber()))->read($user)[0] : [];

            return $fields === [] ? null : self::validText($fields);
        } catch (Throwable $error) {
            $this->client->logger()->error('Mothtrap::currentUser() has no user: ' . $error->getMessage());

            return null;
        }
    }

    /**
     * The transport replaces invalid UTF-8 when it sends. In a page, json_encode()
     * gives no text for it, and the script of the page then has an error.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private static function validText(array $fields): array
    {
        if (json_encode($fields) !== false) {
            return $fields;
        }
        $flags = JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;
        /** @var array<string, mixed> $valid */
        $valid = json_decode((string) json_encode($fields, $flags), true) ?? [];

        return $valid;
    }

    /**
     * The fields that the app chose, null for no user, or the found user with
     * only its id when the resolver has an error.
     *
     * @param  Closure(Authenticatable): mixed  $resolver
     * @return array<mixed>|FoundUser|null
     */
    private function resolve(Closure $resolver, Authenticatable $user): array|FoundUser|null
    {
        try {
            $given = $resolver($user);
            // The app did not choose each field of an object.
            $given = is_object($given) ? UserFields::ofObject($given) : $given;
            if (is_array($given) || $given === null) {
                $given = array_filter($given ?? [], static fn(mixed $value): bool => $value !== null);

                return $given === [] ? null : $given;
            }
            $problem = 'it returned ' . get_debug_type($given) . ', and not an array or null';
        } catch (Throwable $error) {
            $problem = $error->getMessage();
        }
        $this->client->logger()->error('The callback of resolveUserUsing() failed, so the event has only the id of the user: ' . $problem);

        return new FoundUser(self::idOf($user));
    }

    /**
     * The fields of the list in the config. Null when the app has no list.
     *
     * @return array<string, mixed>|null
     */
    private function listed(Authenticatable $user): ?array
    {
        $config = $this->app?->make('config');
        $list = $config instanceof Repository ? UserList::from($config) : null;
        if ($list === null) {
            return null;
        }
        if ($list->problem() !== null) {
            $this->client->logger()->setup($list->problem());
        }
        $fields = [];
        foreach ($list->attributes as $field => $attribute) {
            $value = $field === 'id' && $attribute === 'id' ? self::idOf($user) : $this->attributes->get($user, $attribute);
            if ($value !== null) {
                // An alias must not hide the name of a credential.
                $fields[$field] = $this->scrubber()->isSensitive($attribute) ? Scrubber::FILTERED : $value;
            }
        }

        return $fields + array_filter(['id' => self::idOf($user)], static fn(int|string|null $id): bool => $id !== null);
    }

    /**
     * Reads only the fields that the options allow, and only from an attribute
     * that the query loaded.
     */
    private function found(Authenticatable $user): FoundUser
    {
        $read = function (string $name, bool $allowed) use ($user): ?string {
            if (! $allowed || ($user instanceof Model && ! array_key_exists($name, $user->getAttributes()))) {
                return null;
            }
            $value = $this->attributes->get($user, $name);

            return is_string($value) ? $value : null;
        };
        $options = $this->client->options;

        return new FoundUser(
            self::idOf($user),
            $read('email', $options->sendUserEmail),
            $read('username', $options->sendUserName),
            $read('name', $options->sendUserName),
        );
    }

    private static function idOf(Authenticatable $user): int|string|null
    {
        $id = $user->getAuthIdentifier();

        return is_int($id) ? $id : UserFields::text($id);
    }

    private function scrubber(): Scrubber
    {
        return $this->scrubber ??= RequestCollector::scrubber($this->client->options)->forUser();
    }
}
