<?php

namespace App\Models;

use App\Models\Document;
use App\Models\Invoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Račun dobavljača je verzionisan; promjena računa blokira odobrenje do nezavisne provjere (codex 4.1.5). */
class PartnerBankAccount extends Model
{
    public const STATUS_UNVERIFIED = 'unverified';
    public const STATUS_VERIFIED = 'verified';
    public const STATUS_REPLACED = 'replaced';
    public const STATUS_REJECTED = 'rejected';

    protected $table = 'partner_bank_accounts';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
        ];
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public static function normalizeIban(?string $iban): ?string
    {
        if ($iban === null) {
            return null;
        }
        $n = strtoupper(preg_replace('/\s+/', '', $iban) ?? '');

        return $n === '' ? null : $n;
    }

    public function sourceDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'source_document_id');
    }

    public function invoices(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Invoice::class, 'partner_bank_account_id');
    }
}
