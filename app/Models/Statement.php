<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Statement extends Model
{
    protected $table = 'statements';

    protected $guarded = [];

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
}
