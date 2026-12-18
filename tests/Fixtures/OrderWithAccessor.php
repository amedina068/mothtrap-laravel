<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests\Fixtures;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/**
 * A model with an appended accessor and a hidden attribute. The accessor
 * counts its calls: in a real app it can run a query (audit P8).
 */
final class OrderWithAccessor extends Model
{
    public static int $accessorCalls = 0;

    protected $guarded = [];

    protected $hidden = ['secret_note'];

    protected $appends = ['total'];

    protected function total(): Attribute
    {
        return Attribute::get(static function (): int {
            self::$accessorCalls++;

            return 100;
        });
    }
}
