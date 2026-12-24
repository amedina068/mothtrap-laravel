<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A model with an accessor that loads a relation, as in many apps. The
 * serialization of a collection then makes one query for each model.
 */
final class Invoice extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $appends = ['parts_count'];

    /**
     * @return HasMany<Invoice, $this>
     */
    public function parts(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function getPartsCountAttribute(): int
    {
        return $this->parts->count();
    }

    public static function fill20(): void
    {
        Schema::create('invoices', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('parent_id')->nullable();
        });
        for ($n = 0; $n < 20; $n++) {
            self::query()->create();
        }
    }
}
