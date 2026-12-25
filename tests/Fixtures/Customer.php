<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests\Fixtures;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User;
use RuntimeException;

/**
 * A user with a relation and with accessors.
 */
final class Customer extends User
{
    protected $table = 'members';

    protected $hidden = ['password', 'remember_token'];

    /**
     * @return BelongsTo<Member, $this>
     */
    public function boss(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'boss_id');
    }

    /**
     * @return Attribute<string, never>
     */
    protected function label(): Attribute
    {
        return Attribute::get(fn(): string => $this->nickname . ' #' . $this->id);
    }

    public function getBossNameAttribute(): ?string
    {
        return $this->boss?->name;
    }

    public function getOrderCountAttribute(): int
    {
        return Member::query()->count();
    }

    public function getBrokenAttribute(): never
    {
        throw new RuntimeException('a fault in the app');
    }
}
