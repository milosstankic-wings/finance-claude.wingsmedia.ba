<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaxObligation extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'period_start' => 'date', 'period_end' => 'date', 'due_on' => 'date', 'confirmed_at' => 'datetime',
            'estimated_amount' => 'decimal:4', 'confirmed_amount' => 'decimal:4', 'basis' => 'array',
        ];
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /** Mjerodavan iznos: potvrda knjigovođe, inače procjena, inače null (nepoznato). */
    public function amount(): ?string
    {
        return $this->confirmed_amount ?? $this->estimated_amount;
    }
}
