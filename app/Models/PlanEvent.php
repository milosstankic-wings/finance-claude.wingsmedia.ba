<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlanEvent extends Model
{
    protected $table = 'plan_events';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'due_on' => 'date',
            'expected_on' => 'date',
            'amount' => 'decimal:4',
            'is_probable' => 'boolean',
            'days_overdue' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function scenario(): BelongsTo
    {
        return $this->belongsTo(Scenario::class);
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function realizedTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'realized_transaction_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
