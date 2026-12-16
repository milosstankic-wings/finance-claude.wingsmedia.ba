<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ErpPackage extends Model
{
    protected $table = 'erp_packages';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(ErpSource::class, 'erp_source_id');
    }

    public function records(): HasMany
    {
        return $this->hasMany(ErpRecord::class);
    }
}
