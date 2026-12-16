<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseOrderLine extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'unit_price' => 'decimal:4'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function alias(): BelongsTo
    {
        return $this->belongsTo(ItemAlias::class, 'item_alias_id');
    }

    public function receiptLines(): HasMany
    {
        return $this->hasMany(GoodsReceiptLine::class);
    }

    /** Artikal: direktno izabran ili preko potvrđene šifre dobavljača; null dok mapiranje čeka. */
    public function resolvedItemId(): ?int
    {
        return $this->item_id ?? $this->alias?->item_id;
    }

    public function receivedQuantity(): string
    {
        return $this->receiptLines->reduce(fn ($c, $l) => bcadd($c, (string) $l->quantity, 3), '0.000');
    }

    /** Naručeno − primljeno, nikad ispod nule (višak isporuke nije negativan dolazak). */
    public function outstandingQuantity(): string
    {
        $left = bcsub((string) $this->quantity, $this->receivedQuantity(), 3);

        return bccomp($left, '0', 3) > 0 ? $left : '0.000';
    }
}
