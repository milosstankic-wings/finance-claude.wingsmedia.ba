<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OcrJob extends Model
{
    protected $table = 'ocr_jobs';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'result' => 'array',
            'lease_until' => 'datetime',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
