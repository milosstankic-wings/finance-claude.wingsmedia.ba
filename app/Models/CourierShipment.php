<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourierShipment extends Model
{
    public const STATUSES = ['shipped' => 'poslato', 'delivered' => 'isporučeno', 'returned' => 'vraćeno', 'lost' => 'izgubljeno', 'unknown' => 'nepoznato'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['shipped_on' => 'date', 'delivered_on' => 'date', 'returned_on' => 'date', 'cod_amount' => 'decimal:4', 'settled_amount' => 'decimal:4', 'commission_amount' => 'decimal:4', 'cod_allocated' => 'boolean'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(CourierSettlement::class, 'settlement_id');
    }
}
