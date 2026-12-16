<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class RecurringCost extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['first_due_on' => 'date', 'ends_on' => 'date', 'is_estimate' => 'boolean', 'arrives_as_invoice' => 'boolean', 'interval_months' => 'integer'];
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function amounts(): HasMany
    {
        return $this->hasMany(RecurringCostAmount::class)->orderBy('valid_from')->orderBy('id');
    }

    /** Iznos koji važi na dan: posljednja verzija na ili prije dana. Null = nepoznato. */
    public function amountOn(Carbon $date): ?string
    {
        return $this->amounts->filter(fn ($a) => $a->valid_from->toDateString() <= $date->toDateString())->last()?->amount;
    }

    public function isActiveOn(Carbon $date): bool
    {
        return $this->ends_on === null || $this->ends_on->toDateString() >= $date->toDateString();
    }
}
