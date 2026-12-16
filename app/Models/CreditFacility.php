<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CreditFacility extends Model
{
    protected $table = 'credit_facilities';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'maturity_date' => 'date',
            'as_of' => 'date',
            'principal_interest_split_unknown' => 'boolean',
            'interest_rate_pct' => 'decimal:4',
            'limit_amount' => 'decimal:4',
            'drawn_amount' => 'decimal:4',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function bank(): BelongsTo
    {
        return $this->belongsTo(Bank::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }
}
