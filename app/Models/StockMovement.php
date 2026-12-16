<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovement extends Model
{
    public const KINDS = ['opening' => 'početno stanje', 'receipt' => 'prijem', 'sale' => 'prodaja', 'return' => 'povrat', 'transfer_in' => 'transfer ulaz', 'transfer_out' => 'transfer izlaz', 'adjustment' => 'usklađenje'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['moved_on' => 'date', 'quantity' => 'decimal:3', 'unit_cost' => 'decimal:4', 'applied' => 'boolean'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function alias(): BelongsTo
    {
        return $this->belongsTo(ItemAlias::class, 'item_alias_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'location_id');
    }
}
