<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Scenario extends Model
{
    protected $table = 'scenarios';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'assumptions' => 'array',
            'is_default' => 'boolean',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function planEvents(): HasMany
    {
        return $this->hasMany(PlanEvent::class);
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(ForecastSnapshot::class);
    }
}
