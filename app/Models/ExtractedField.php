<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExtractedField extends Model
{
    protected $table = 'extracted_fields';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'bbox' => 'array',
            'confirmed' => 'boolean',
            'confidence' => 'decimal:4',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
