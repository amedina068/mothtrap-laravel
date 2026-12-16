<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Tests\Fixtures;

use RuntimeException;

final class CheckoutController
{
    public function store(): never
    {
        throw new RuntimeException('Payment failed');
    }
}
