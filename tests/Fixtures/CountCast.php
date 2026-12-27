<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests\Fixtures;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A cast that makes a query.
 *
 * @implements CastsAttributes<int, int>
 */
final class CountCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): int
    {
        return Member::query()->count();
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return $value;
    }
}
