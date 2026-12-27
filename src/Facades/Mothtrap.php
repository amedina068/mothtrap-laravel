<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use Mothtrap\Laravel\MothtrapManager;

/**
 * @method static ?string captureException(\Throwable $throwable, array<string, mixed> $mechanism = [], ?\Mothtrap\Level $level = null, array<string, mixed> $fields = [])
 * @method static ?string captureMessage(string $message, \Mothtrap\Level|string $level = \Mothtrap\Level::Info, array<array-key, mixed> $params = [], array<string, mixed> $fields = [])
 * @method static ?string captureEvent(array<mixed> $event, ?\Throwable $hint = null)
 * @method static void addBreadcrumb(string $message = '', string $category = 'default', string $type = 'default', \Mothtrap\Level $level = \Mothtrap\Level::Info, array<string, mixed> $data = [])
 * @method static void setUser(array<string, mixed>|object|null $user)
 * @method static array<string, mixed>|null currentUser()
 * @method static void configureScope(callable $callback)
 * @method static mixed withScope(callable $callback)
 * @method static \Mothtrap\Scope getScope()
 * @method static void reset()
 * @method static list<\Mothtrap\Transport\SendResult> flush()
 * @method static ?string lastEventId()
 * @method static void resolveUserUsing(callable $resolver)
 * @method static \Mothtrap\Client client()
 *
 * @see MothtrapManager
 * @see \Mothtrap\Client
 */
final class Mothtrap extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return MothtrapManager::class;
    }
}
