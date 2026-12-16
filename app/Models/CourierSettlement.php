<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CourierSettlement extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['period_start' => 'date', 'period_end' => 'date', 'settled_on' => 'date', 'collected_amount' => 'decimal:4', 'commission_amount' => 'decimal:4', 'net_amount' => 'decimal:4', 'declared_net_amount' => 'decimal:4'];
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(CourierShipment::class, 'settlement_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
