<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests\Fixtures;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

final class SilentException extends RuntimeException implements ShouldntReport {}
