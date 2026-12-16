<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Item extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['last_cost' => 'decimal:4', 'is_active' => 'boolean'];
    }

    public function aliases(): HasMany
    {
        return $this->hasMany(ItemAlias::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function lots(): HasMany
    {
        return $this->hasMany(StockLot::class);
    }
}
