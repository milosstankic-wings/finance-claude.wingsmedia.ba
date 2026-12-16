<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ForecastSnapshot extends Model
{
    protected $table = 'forecast_snapshots';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'as_of' => 'date',
            'daily' => 'array',
            'summary' => 'array',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function scenario(): BelongsTo
    {
        return $this->belongsTo(Scenario::class);
    }

    public function errors(): HasMany
    {
        return $this->hasMany(ForecastError::class);
    }
}
