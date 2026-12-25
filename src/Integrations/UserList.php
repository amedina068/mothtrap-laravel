<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Illuminate\Contracts\Config\Repository;

/**
 * The list of user fields that the app chose in its config. It is the key
 * "user" of a log channel with the driver mothtrap, or of config/mothtrap.php:
 *
 *     'user' => ['id', 'username' => 'nickname', 'plan'],
 *
 * The first log channel with the key wins, and then config/mothtrap.php.
 */
final class UserList
{
    /**
     * @param  array<string, string>  $attributes  The attribute of the user for each field of the event.
     * @param  string  $source  The place of the list.
     * @param  list<string>  $wrong  The entries that are not a text.
     */
    private function __construct(
        public readonly array $attributes,
        public readonly string $source,
        private readonly array $wrong,
    ) {}

    /**
     * Null when the app gives no list.
     */
    public static function from(Repository $config): ?self
    {
        $channels = $config->get('logging.channels');
        foreach (is_array($channels) ? $channels : [] as $name => $channel) {
            if (is_array($channel) && ($channel['driver'] ?? null) === 'mothtrap' && isset($channel['user'])) {
                return self::read($channel['user'], "the channel {$name} in config/logging.php");
            }
        }
        $value = $config->get('mothtrap.user');

        return $value === null ? null : self::read($value, 'config/mothtrap.php');
    }

    /**
     * The mistake in the list, or null.
     */
    public function problem(): ?string
    {
        return $this->wrong === [] ? null : sprintf('The key "user" of %s must be a list of attribute names. The SDK ignores: %s.', $this->source, implode(', ', $this->wrong));
    }

    private static function read(mixed $value, string $source): self
    {
        $attributes = $wrong = [];
        // One name with no array has only one meaning. An empty env value is an
        // empty list.
        foreach (is_array($value) ? $value : ($value === '' ? [] : [$value]) as $field => $attribute) {
            if (is_string($attribute) && $attribute !== '') {
                $attributes[is_string($field) ? $field : $attribute] = $attribute;
            } else {
                $wrong[] = is_string($field) ? $field : get_debug_type($attribute);
            }
        }

        return new self($attributes, $source, $wrong);
    }
}
