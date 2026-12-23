<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests\Support;

use Illuminate\Cache\ArrayStore;

/**
 * A cache store of the app that writes the name of each call to a file. The
 * processes of a test can share the file.
 */
final class CountingCacheStore extends ArrayStore
{
    public function __construct(private readonly string $file)
    {
        parent::__construct();
    }

    public function get($key)
    {
        $this->count('get ' . $key);

        return parent::get($key);
    }

    public function put($key, $value, $seconds)
    {
        $this->count('put ' . $key);

        return parent::put($key, $value, $seconds);
    }

    private function count(string $call): void
    {
        file_put_contents($this->file, $call . "\n", FILE_APPEND);
    }
}
