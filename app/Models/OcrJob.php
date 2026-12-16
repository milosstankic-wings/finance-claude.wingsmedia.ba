<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OcrJob extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_LEASED = 'leased';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    public const STATUS_PERMANENT_FAILURE = 'permanent_failure';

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

    public function isOpen(): bool
    {
        return in_array($this->status, [self::STATUS_QUEUED, self::STATUS_LEASED], true);
    }
}
