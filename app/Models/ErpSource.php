<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ErpSource extends Model
{
    protected $table = 'erp_sources';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'last_package_at' => 'datetime',
            'last_reliable_cutoff' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function packages(): HasMany
    {
        return $this->hasMany(ErpPackage::class);
    }

    public function records(): HasMany
    {
        return $this->hasMany(ErpRecord::class);
    }

    public function discrepancies(): HasMany
    {
        return $this->hasMany(ErpDiscrepancy::class);
    }
}
