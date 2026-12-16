<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ErpRecord extends Model
{
    protected $table = 'erp_records';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'source_modified_at' => 'datetime',
        ];
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(ErpPackage::class, 'erp_package_id');
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(ErpSource::class, 'erp_source_id');
    }
}
