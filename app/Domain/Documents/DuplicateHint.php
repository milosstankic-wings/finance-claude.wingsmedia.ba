<?php

namespace App\Domain\Documents;

use App\Models\Document;
use Illuminate\Support\Collection;

/**
 * Mogući duplikati na nivou dokumenta: isti partner + normalizovan broj + godina (codex 4.1.6).
 * Fotografija i PDF iste fakture idu na pregled, nikad automatsko spajanje.
 * Ako postoji App\Domain\Invoices\DuplicateDetector (grana Invoices), pita i njega.
 */
class DuplicateHint
{
    public static function normalizeNumber(?string $number): ?string
    {
        if ($number === null) {
            return null;
        }
        $n = mb_strtoupper(preg_replace('/[^A-Za-z0-9]/u', '', $number) ?? '');
        $n = ltrim($n, '0');

        return $n === '' ? null : $n;
    }

    /** @return Collection<int, Document> */
    public function forDocument(Document $document): Collection
    {
        $hits = collect();
        $normalized = self::normalizeNumber($document->number);
        $year = $document->document_date?->year;

        if ($normalized !== null) {
            $candidates = Document::query()
                ->where('organization_id', $document->organization_id)
                ->where('id', '!=', $document->id)
                ->whereNotIn('status', [Document::STATUS_SPLIT, Document::STATUS_REJECTED])
                ->when($document->partner_id, fn ($q) => $q->where('partner_id', $document->partner_id))
                ->whereNotNull('number')
                ->get()
                ->filter(function (Document $other) use ($normalized, $year) {
                    if (self::normalizeNumber($other->number) !== $normalized) {
                        return false;
                    }
                    $otherYear = $other->document_date?->year;

                    return $year === null || $otherYear === null || $otherYear === $year;
                });
            $hits = $hits->merge($candidates);
        }

        // isti fajl (hash) u drugom dokumentu, npr. ponovni unos istog PDF-a
        $sameFile = Document::query()->where('file_id', $document->file_id)->where('id', '!=', $document->id)
            ->whereNull('parent_document_id')->whereNotIn('status', [Document::STATUS_SPLIT])->get();
        $hits = $hits->merge($sameFile);

        $detector = 'App\\Domain\\Invoices\\DuplicateDetector';
        if (class_exists($detector) && method_exists($detector, 'forDocument')) {
            try {
                $extra = app($detector)->forDocument($document);
                if ($extra instanceof Collection || is_array($extra)) {
                    foreach ($extra as $item) {
                        if ($item instanceof Document) {
                            $hits->push($item);
                        }
                    }
                }
            } catch (\Throwable) {
                // grana Invoices možda još nije spremna; dokumentni duplikati su dovoljni
            }
        }

        return $hits->unique('id')->values();
    }

    public function mark(Document $document): Document
    {
        $hits = $this->forDocument($document);
        $first = $hits->first();
        if ($first && $document->possible_duplicate_of !== $first->id) {
            $document->update(['possible_duplicate_of' => $first->id]);
        }

        return $document;
    }
}
