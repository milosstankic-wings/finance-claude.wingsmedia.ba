<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Transaction extends Model
{
    protected $table = 'transactions';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'booked_on' => 'date',
            'value_date' => 'date',
            'fx_rate' => 'decimal:8',
            'amount' => 'decimal:4',
            'amount_bam' => 'decimal:4',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(Statement::class);
    }

    public function statementLine(): BelongsTo
    {
        return $this->belongsTo(StatementLine::class);
    }

    public function transferLink(): BelongsTo
    {
        return $this->belongsTo(TransferLink::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(Allocation::class);
    }
}
