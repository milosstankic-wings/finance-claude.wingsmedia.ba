<?php

namespace App\Domain\Documents;

use App\Domain\Audit\Audit;
use App\Models\Document;
use App\Models\DocumentPage;
use App\Models\StoredFile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Dokumenti i stranice: kreiranje iz fajla, okretanje, slaganje, razdvajanje i spajanje.
 * Original (StoredFile) se nikad ne mijenja; sve operacije rade nad zapisima stranica i verzijama.
 */
class DocumentService
{
    public function __construct(private readonly Audit $audit) {}

    public function createFromFile(StoredFile $file, ?User $user = null, array $hints = []): Document
    {
        if ($file->quarantine_status === StoredFile::QUARANTINE_REJECTED) {
            throw new IntakeException($file->quarantine_note ?? 'Fajl je odbijen u karantinu.');
        }
        if (! $file->isQuarantineClean()) {
            throw new IntakeException('Fajl još nije prošao karantin.');
        }

        return DB::transaction(function () use ($file, $user, $hints) {
            $document = Document::create([
                'organization_id' => $file->organization_id,
                'file_id' => $file->id,
                'type' => $hints['type'] ?? 'unknown',
                'direction' => $hints['direction'] ?? null,
                'status' => Document::STATUS_RECEIVED,
                'partner_id' => $hints['partner_id'] ?? null,
                'created_by' => $user?->id,
            ]);
            $pages = max(1, (int) ($file->pages ?? 1));
            for ($i = 1; $i <= $pages; $i++) {
                DocumentPage::create([
                    'document_id' => $document->id,
                    'page_no' => $i,
                    'source_page_no' => $i,
                    'rotation' => 0,
                ]);
            }
            $this->audit->record('document.created', $document, null, ['file_id' => $file->id, 'pages' => $pages], null, $user?->id);

            return $document;
        });
    }

    public function rotate(DocumentPage $page, int $degrees, ?User $user = null): DocumentPage
    {
        if ($degrees % 90 !== 0) {
            throw new InvalidArgumentException('Okretanje je moguće samo za 90, 180 ili 270 stepeni.');
        }
        $old = $page->rotation;
        $page->rotation = (($page->rotation + $degrees) % 360 + 360) % 360;
        $page->save();
        $this->audit->record('document.page_rotated', $page->document, ['rotation' => $old], ['page_no' => $page->page_no, 'rotation' => $page->rotation], null, $user?->id);

        return $page;
    }

    /** @param  list<int>  $order  ID-jevi stranica u novom redoslijedu */
    public function reorder(Document $document, array $order, ?User $user = null): Document
    {
        $pages = $document->pages()->get()->keyBy('id');
        if (count($order) !== $pages->count() || array_diff($order, $pages->keys()->all()) !== []) {
            throw new InvalidArgumentException('Redoslijed mora sadržati tačno sve stranice dokumenta.');
        }
        DB::transaction(function () use ($pages, $order) {
            // privremeni brojevi da se izbjegne sudar jedinstvenog ključa
            foreach ($order as $i => $id) {
                $pages[$id]->update(['page_no' => 1000 + $i]);
            }
            foreach ($order as $i => $id) {
                $pages[$id]->update(['page_no' => $i + 1]);
            }
        });
        $this->audit->record('document.pages_reordered', $document, null, ['order' => $order], null, $user?->id);

        return $document->refresh();
    }

    /**
     * Razdvaja više faktura iz jednog PDF-a. Svaka grupa je lista ID-jeva stranica.
     * Original ostaje sa statusom split; novi dokumenti dijele isti fajl i nose parent_document_id.
     *
     * @param  list<list<int>>  $groups
     * @return list<Document>
     */
    public function split(Document $document, array $groups, ?User $user = null): array
    {
        $pages = $document->pages()->get()->keyBy('id');
        $all = array_merge(...array_values($groups));
        if (count($groups) < 2 || count($all) !== count(array_unique($all)) || array_diff($all, $pages->keys()->all()) !== []) {
            throw new InvalidArgumentException('Razdvajanje traži najmanje dvije grupe koje zajedno sadrže postojeće stranice, bez ponavljanja.');
        }

        return DB::transaction(function () use ($document, $groups, $pages, $user) {
            $children = [];
            foreach ($groups as $group) {
                $child = Document::create([
                    'organization_id' => $document->organization_id,
                    'file_id' => $document->file_id,
                    'type' => 'unknown',
                    'status' => Document::STATUS_RECEIVED,
                    'parent_document_id' => $document->id,
                    'created_by' => $user?->id,
                ]);
                foreach (array_values($group) as $i => $pageId) {
                    $src = $pages[$pageId];
                    DocumentPage::create([
                        'document_id' => $child->id,
                        'page_no' => $i + 1,
                        'file_id' => $src->file_id,
                        'source_page_no' => $src->source_page_no,
                        'rotation' => $src->rotation,
                        'text' => $src->text,
                        'text_source' => $src->text_source,
                        'quality_warnings' => $src->quality_warnings,
                    ]);
                }
                $children[] = $child;
            }
            $document->update(['status' => Document::STATUS_SPLIT]);
            $this->audit->record('document.split', $document, null, ['children' => array_map(fn ($c) => $c->id, $children), 'groups' => $groups], null, $user?->id);

            return $children;
        });
    }

    /**
     * Spaja više dokumenata (npr. dvije fotografije iste fakture) u novi dokument. Izvori ostaju, status split.
     *
     * @param  list<Document>  $documents
     */
    public function merge(array $documents, ?User $user = null): Document
    {
        if (count($documents) < 2) {
            throw new InvalidArgumentException('Spajanje traži najmanje dva dokumenta.');
        }
        $orgIds = array_unique(array_map(fn (Document $d) => $d->organization_id, $documents));
        if (count($orgIds) !== 1) {
            throw new InvalidArgumentException('Dokumenti moraju pripadati istoj organizaciji.');
        }

        return DB::transaction(function () use ($documents, $user) {
            $first = $documents[0];
            $merged = Document::create([
                'organization_id' => $first->organization_id,
                'file_id' => $first->file_id,
                'type' => 'unknown',
                'status' => Document::STATUS_RECEIVED,
                'created_by' => $user?->id,
            ]);
            $n = 0;
            foreach ($documents as $doc) {
                foreach ($doc->pages()->get() as $src) {
                    DocumentPage::create([
                        'document_id' => $merged->id,
                        'page_no' => ++$n,
                        'file_id' => $src->file_id ?? $doc->file_id,
                        'source_page_no' => $src->source_page_no,
                        'rotation' => $src->rotation,
                        'text' => $src->text,
                        'text_source' => $src->text_source,
                        'quality_warnings' => $src->quality_warnings,
                    ]);
                }
                $doc->update(['status' => Document::STATUS_SPLIT]);
                $merged->links()->create(['linked_type' => Document::class, 'linked_id' => $doc->id, 'relation' => 'source']);
            }
            $this->audit->record('document.merged', $merged, null, ['sources' => array_map(fn ($d) => $d->id, $documents)], null, $user?->id);

            return $merged;
        });
    }

    /**
     * Promjena polja zaglavlja je nova verzija uz revizijski zapis sa starim i novim vrijednostima.
     *
     * @param  array<string, mixed>  $fields
     */
    public function updateHeader(Document $document, array $fields, ?User $user = null, ?string $reason = null): Document
    {
        $fields = array_intersect_key($fields, array_flip(Document::HEADER_FIELDS));
        if ($fields === []) {
            return $document;
        }
        $document->fill($fields);
        if (! $document->isDirty()) {
            return $document;
        }
        // model napravljen preko create() nema učitan podrazumijevani version iz baze
        $current = $document->getAttribute('version') ?? Document::whereKey($document->id)->value('version') ?? 1;
        $document->version = (int) $current + 1;
        $this->audit->changed('document.header_changed', $document, $reason);
        $document->save();

        return $document;
    }

    public function setStatus(Document $document, string $status, ?User $user = null, ?string $reason = null): Document
    {
        $old = $document->status;
        $document->status = $status;
        if ($status === Document::STATUS_REJECTED) {
            $document->reject_reason = $reason;
        }
        if ($status === Document::STATUS_VERIFIED) {
            $document->verified_by = $user?->id;
            $document->verified_at = now();
        }
        $document->save();
        $this->audit->record('document.status', $document, ['status' => $old], ['status' => $status], $reason, $user?->id);

        return $document;
    }
}
