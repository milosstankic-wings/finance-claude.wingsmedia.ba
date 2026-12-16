<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class StoredFile extends Model
{
    public const QUARANTINE_PENDING = 'pending';

    public const QUARANTINE_CLEAN = 'clean';

    public const QUARANTINE_REJECTED = 'rejected';

    protected $table = 'files';

    protected $guarded = [];

    /** Postavlja se u toku zahtjeva kad je isti hash već postojao: nije nov zapis (codex 4.1.6). Ne čuva se u bazi. */
    public bool $duplicateUpload = false;

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class, 'file_id');
    }

    public function isQuarantineClean(): bool
    {
        return $this->quarantine_status === self::QUARANTINE_CLEAN;
    }

    public function isPdf(): bool
    {
        return ($this->detected_mime ?? $this->mime) === 'application/pdf';
    }

    public function isImage(): bool
    {
        return str_starts_with((string) ($this->detected_mime ?? $this->mime), 'image/');
    }

    /** Apsolutna putanja originala na privatnom disku. Pristup samo kroz autorizovanu rutu ili domen. */
    public function absolutePath(): string
    {
        return Storage::disk(config('documents.disk'))->path($this->storage_key);
    }
}
