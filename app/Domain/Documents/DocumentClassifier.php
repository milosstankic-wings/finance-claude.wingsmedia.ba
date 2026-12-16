<?php

namespace App\Domain\Documents;

use App\Domain\Extraction\FieldSet;
use App\Models\Document;
use App\Models\Partner;

/**
 * Iz izvučenih polja postavlja tip, smjer, partnera i zaglavlje dokumenta i prelazi u status „Prepoznato“.
 * Ne mijenja polja koja je korisnik već potvrdio (verzija > 1 ili status iznad recognized).
 */
class DocumentClassifier
{
    public function __construct(private readonly DocumentService $documents) {}

    public function classify(Document $document, FieldSet $fields): Document
    {
        if (! in_array($document->status, [Document::STATUS_RECEIVED, Document::STATUS_RECOGNIZED], true)) {
            return $document;
        }

        $type = $fields->value('document_type');
        $header = [
            'type' => in_array($type, Document::TYPES, true) ? $type : 'unknown',
            'direction' => in_array($fields->value('direction'), ['in', 'out'], true) ? $fields->value('direction') : null,
            'number' => $fields->value('number'),
            'document_date' => $fields->value('issue_date'),
            'due_date' => $fields->value('due_date'),
            'currency' => $fields->value('currency'),
            'total_amount' => $fields->value('total_amount'),
        ];

        $partnerId = $this->findPartner($document, $fields);
        if ($partnerId !== null) {
            $header['partner_id'] = $partnerId;
        }

        // Prvi prolaz: zaglavlje ide direktno bez nove verzije (dokument još nema potvrđenih podataka).
        if ((int) ($document->version ?? 1) === 1 && $document->status === Document::STATUS_RECEIVED) {
            $document->fill(array_filter($header, fn ($v) => $v !== null));
            $document->status = Document::STATUS_RECOGNIZED;
            $document->save();
        } else {
            $this->documents->updateHeader($document, array_filter($header, fn ($v) => $v !== null), null, 'Ponovna klasifikacija');
        }

        return $document->refresh();
    }

    private function findPartner(Document $document, FieldSet $fields): ?int
    {
        $taxId = $fields->value('partner_tax_id');
        $vatId = $fields->value('partner_vat_id');
        $q = Partner::query()->where('organization_id', $document->organization_id);
        if ($taxId) {
            $id = (clone $q)->where('tax_id', $taxId)->value('id');
            if ($id) {
                return $id;
            }
        }
        if ($vatId) {
            $id = (clone $q)->where('vat_id', $vatId)->value('id');
            if ($id) {
                return $id;
            }
        }

        return null;
    }
}
