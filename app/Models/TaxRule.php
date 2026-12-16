<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TaxRule extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['valid_from' => 'date', 'rate' => 'decimal:4', 'fixed_amount' => 'decimal:4'];
    }
}
