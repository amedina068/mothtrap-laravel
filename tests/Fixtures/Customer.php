<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests\Fixtures;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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

    /**
     * The app did not open this connection before.
     */
    public function getOtherCountAttribute(): int
    {
        return DB::connection('other')->table('members')->count();
    }

    /**
     * The log line makes an event, and the event reads the user again.
     */
    public function getNoisyCountAttribute(): int
    {
        Log::warning('in the accessor');

        return Member::query()->count();
    }

    public function getBrokenAttribute(): never
    {
        throw new RuntimeException('a fault in the app');
    }
}
