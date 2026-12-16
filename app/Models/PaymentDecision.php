<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentDecision extends Model
{
    protected $table = 'payment_decisions';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'decision_date' => 'date',
            'new_expected_on' => 'date',
            'amount' => 'decimal:4',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function planEvent(): BelongsTo
    {
        return $this->belongsTo(PlanEvent::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
