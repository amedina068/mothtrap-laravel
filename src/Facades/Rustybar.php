<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use Rustybar\Laravel\RustybarManager;

/**
 * @method static ?string captureException(\Throwable $throwable, array<string, mixed> $mechanism = [], ?\Rustybar\Level $level = null, array<string, mixed> $fields = [])
 * @method static ?string captureMessage(string $message, \Rustybar\Level|string $level = \Rustybar\Level::Info, array<array-key, mixed> $params = [], array<string, mixed> $fields = [])
 * @method static ?string captureEvent(array<mixed> $event, ?\Throwable $hint = null)
 * @method static void addBreadcrumb(string $message = '', string $category = 'default', string $type = 'default', \Rustybar\Level $level = \Rustybar\Level::Info, array<string, mixed> $data = [])
 * @method static void configureScope(callable $callback)
 * @method static mixed withScope(callable $callback)
 * @method static \Rustybar\Scope getScope()
 * @method static list<\Rustybar\Transport\SendResult> flush()
 * @method static ?string lastEventId()
 * @method static void resolveUserUsing(callable $resolver)
 * @method static \Rustybar\Client client()
 *
 * @see RustybarManager
 * @see \Rustybar\Client
 */
final class Rustybar extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return RustybarManager::class;
    }
}
