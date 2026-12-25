<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests\Fixtures;

final class LogLines
{
    /** @var list<string> */
    public static array $lines = [];

    public function add(string $line): void
    {
        self::$lines[] = $line;
    }
}
