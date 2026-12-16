<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BankAccount extends Model
{
    protected $table = 'bank_accounts';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'opening_balance_date' => 'date',
            'is_active' => 'boolean',
            'overdraft_limit' => 'decimal:4',
            'opening_balance' => 'decimal:4',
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

    public function statements(): HasMany
    {
        return $this->hasMany(Statement::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function creditFacilities(): HasMany
    {
        return $this->hasMany(CreditFacility::class);
    }

    public function cardReservations(): HasMany
    {
        return $this->hasMany(CardReservation::class);
    }
}
