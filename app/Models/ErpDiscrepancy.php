<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ErpDiscrepancy extends Model
{
    protected $table = 'erp_discrepancies';

    protected $guarded = [];

    public function source(): BelongsTo
    {
        return $this->belongsTo(ErpSource::class, 'erp_source_id');
    }

    public function record(): BelongsTo
    {
        return $this->belongsTo(ErpRecord::class, 'erp_record_id');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
