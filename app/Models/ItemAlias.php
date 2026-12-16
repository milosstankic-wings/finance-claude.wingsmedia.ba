<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ItemAlias extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_SUGGESTED = 'suggested';

    public const STATUS_MAPPED = 'mapped';

    public const STATUS_IGNORED = 'ignored';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['raw' => 'array', 'confirmed_at' => 'datetime'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function suggestedItem(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'suggested_item_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }
}
