<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Bank extends Model
{
    protected $table = 'banks';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'statement_sender_addresses' => 'array',
        ];
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(BankAccount::class);
    }
}
