<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Raspodjela više-prema-više: faktura ↔ transakcija / avans / knjižno odobrenje / kompenzacija / gotovina.
 * Iznos je pozitivan; tip određuje smjer. Poništenje je nova raspodjela istog tipa s negativnim iznosom i reverses_allocation_id.
 */
class Allocation extends Model
{
    public const TYPE_PAYMENT = 'payment';
    public const TYPE_ADVANCE_APPLIED = 'advance_applied';
    public const TYPE_REFUND = 'refund';
    public const TYPE_CREDIT_NOTE = 'credit_note';
    public const TYPE_OFFSET = 'offset';
    public const TYPE_CASH = 'cash';

    public const TYPES = [
        self::TYPE_PAYMENT, self::TYPE_ADVANCE_APPLIED, self::TYPE_REFUND, self::TYPE_CREDIT_NOTE, self::TYPE_OFFSET, self::TYPE_CASH,
    ];

    protected $table = 'allocations';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:4',
            'fx_rate' => 'decimal:8',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function counterInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'counter_invoice_id');
    }

    public function reverses(): BelongsTo
    {
        return $this->belongsTo(Allocation::class, 'reverses_allocation_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isReversal(): bool
    {
        return $this->reverses_allocation_id !== null;
    }
}
