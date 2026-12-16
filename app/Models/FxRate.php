<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FxRate extends Model
{
    protected $table = 'fx_rates';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'rate_date' => 'date',
            'rate_to_bam' => 'decimal:8',
        ];
    }
}
