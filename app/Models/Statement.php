<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Statement extends Model
{
    public const STATUS_STAGED = 'staged';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_NEEDS_REVIEW = 'needs_review';

    public const STATUS_DUPLICATE = 'duplicate';

    public const STATUS_REJECTED = 'rejected';

    protected $table = 'statements';

    protected $guarded = [];

    /** Ishod posljednjeg uvoza (accepted, needs_review, duplicate, staged). Nije kolona, postavlja ga StatementImportService. */
    public ?string $import_outcome = null;

    protected function casts(): array
    {
        return [
            'statement_date' => 'date',
            'control_results' => 'array',
            'accepted_at' => 'datetime',
            'opening_balance' => 'decimal:4',
            'closing_balance' => 'decimal:4',
            'total_debit' => 'decimal:4',
            'total_credit' => 'decimal:4',
            'credit_limit' => 'decimal:4',
            'credit_drawn' => 'decimal:4',
        ];
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'file_id');
    }

    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    public function acceptor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(StatementLine::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /** @return list<array{code:string, ok:?bool, message:string, expected:?string, actual:?string}> */
    public function failedControls(): array
    {
        return array_values(array_filter($this->control_results ?? [], fn ($r) => ($r['ok'] ?? null) === false));
    }
}
