<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExportLog extends Model
{
    protected $table = 'exports_log';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'filters' => 'array',
            'sensitive' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
