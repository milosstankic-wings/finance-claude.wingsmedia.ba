<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CardReservation extends Model
{
    protected $table = 'card_reservations';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'reserved_on' => 'date',
            'amount' => 'decimal:4',
        ];
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function settledTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'settled_transaction_id');
    }
}
