<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Document extends Model
{
    // Statusi obrade dokumenta (odvojeno od odobrenja obaveze, codex 4.1.7)
    public const STATUS_RECEIVED = 'received';

    public const STATUS_RECOGNIZED = 'recognized';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_AWAITING_APPROVAL = 'awaiting_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_DUPLICATE = 'duplicate';

    public const STATUS_SPLIT = 'split';

    public const TYPES = [
        'invoice', 'proforma', 'advance_invoice', 'final_invoice', 'credit_note', 'delivery_note', 'goods_receipt',
        'customs', 'transport', 'contract', 'statement', 'other', 'unknown',
    ];

    /** Polja zaglavlja čija promjena pravi novu verziju i ide u reviziju. */
    public const HEADER_FIELDS = ['type', 'direction', 'partner_id', 'number', 'document_date', 'due_date', 'currency', 'total_amount'];

    protected $table = 'documents';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'document_date' => 'date',
            'due_date' => 'date',
            'verified_at' => 'datetime',
            'total_amount' => 'decimal:4',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'file_id');
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function possibleDuplicateOf(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'possible_duplicate_of');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'parent_document_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function pages(): HasMany
    {
        return $this->hasMany(DocumentPage::class)->orderBy('page_no');
    }

    public function ocrJobs(): HasMany
    {
        return $this->hasMany(OcrJob::class);
    }

    public function fields(): HasMany
    {
        return $this->hasMany(ExtractedField::class);
    }

    public function links(): HasMany
    {
        return $this->hasMany(DocumentLink::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function children(): HasMany
    {
        return $this->hasMany(Document::class, 'parent_document_id');
    }

    /** Dokument čeka OCR dok ima stranica bez teksta i otvorenih OCR poslova. */
    public function isAwaitingOcr(): bool
    {
        return $this->ocrJobs()->whereIn('status', [OcrJob::STATUS_QUEUED, OcrJob::STATUS_LEASED])->exists();
    }

    /** Spojen tekst svih stranica, redom. Null ako nijedna stranica nema tekst. */
    public function fullText(): ?string
    {
        $texts = $this->pages()->pluck('text')->filter(fn ($t) => $t !== null && $t !== '')->all();

        return $texts === [] ? null : implode("\n\f\n", $texts);
    }

    /** Vrijednost potvrđenog polja ako postoji, inače prvog predloženog. */
    public function fieldValue(string $field): ?string
    {
        $row = $this->fields()->where('field', $field)->orderByDesc('confirmed')->orderByDesc('confidence')->first();

        return $row?->value;
    }
}
