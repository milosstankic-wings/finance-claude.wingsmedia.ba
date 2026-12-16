<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransferLink extends Model
{
    protected $table = 'transfer_links';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'fx_rate' => 'decimal:8',
            'conversion_cost_bam' => 'decimal:4',
        ];
    }

    public function outTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'out_transaction_id');
    }

    public function inTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'in_transaction_id');
    }

    public function feeTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'fee_transaction_id');
    }
}
