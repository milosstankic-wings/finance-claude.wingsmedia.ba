<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ForecastError extends Model
{
    protected $table = 'forecast_errors';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'week_start' => 'date',
            'forecast_inflow' => 'decimal:4',
            'actual_inflow' => 'decimal:4',
            'forecast_outflow' => 'decimal:4',
            'actual_outflow' => 'decimal:4',
        ];
    }

    public function snapshot(): BelongsTo
    {
        return $this->belongsTo(ForecastSnapshot::class, 'forecast_snapshot_id');
    }
}
