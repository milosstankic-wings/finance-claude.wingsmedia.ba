<?php

namespace App\Domain\Erp;

use App\Domain\Audit\Audit;
use App\Domain\Invoices\AllocationService;
use App\Domain\Invoices\InvoiceNumber;
use App\Domain\Invoices\InvoiceStatus;
use App\Domain\Invoices\InvoiceType;
use App\Domain\Invoices\OpenAmount;
use App\Domain\Money\Money;
use App\Domain\Receivables\PaymentTerms;
use App\Models\Allocation;
use App\Models\ErpDiscrepancy;
use App\Models\ErpRecord;
use App\Models\ErpSource;
use App\Models\Invoice;
use App\Models\Partner;
use Illuminate\Support\Carbon;

/**
 * Fakture i otvorene stavke iz PANTHEON-a (pogledi wf.ulazne_fakture, wf.izlazne_fakture, wf.otvorene_stavke; docs/PANTHEON.md §3).
 * ERP je izvor istine za ono što je proknjiženo, ali ne mijenja tiho zapis u aplikaciji: razlika ostaje vidljiva (erp_discrepancies)
 * dok je neko ne riješi. Nepoznato polje ostaje null.
 */
class ErpInvoiceMapper
{
    public function __construct(private readonly Audit $audit, private readonly AllocationService $allocations) {}

    public function mapInvoice(ErpSource $source, ErpRecord $record, string $direction): array
    {
        $p = $record->payload;
        if (empty($p['number']) || ! isset($p['gross_amount']) || empty($p['partner_source_id'])) {
            return ['status' => 'pending']; // nepotpun zapis čeka ispravan pogled, ne izmišlja se
        }
        $partner = $this->partner($source, (string) $p['partner_source_id']);
        if (! $partner) {
            return ['status' => 'pending']; // partner još nije stigao
        }
        $gross = Money::fromMachine((string) $p['gross_amount']);
        if ($gross === null) {
            return ['status' => 'pending'];
        }
        $isCredit = ($p['type'] ?? null) === InvoiceType::CREDIT_NOTE;
        if ($isCredit) {
            $gross = Money::abs($gross); // ERP vodi povrat kao negativan iznos, aplikacija kao pozitivno odobrenje koje umanjuje fakturu
        }
        $issue = ! empty($p['issue_date']) ? Carbon::parse($p['issue_date']) : null;
        $due = ! empty($p['due_date']) ? Carbon::parse($p['due_date']) : null;
        if ($direction === 'receivable' && ! $isCredit) {
            $due = PaymentTerms::dueDate($partner, $issue, $due);
        }
        $invoice = Invoice::where('organization_id', $source->organization_id)->where('erp_source_id', $record->source_id)->where('direction', $direction)->first()
            ?? Invoice::where('organization_id', $source->organization_id)->where('partner_id', $partner->id)->where('direction', $direction)
                ->where('normalized_number', InvoiceNumber::normalize($p['number']))->where('fiscal_year', InvoiceNumber::fiscalYear($issue))->whereNull('erp_source_id')->first();

        $version = 1;
        if (! $invoice) {
            // Isti broj pod novim ID-em: dokument je u ERP-u obrisan pa ponovo unesen. Stornirana faktura ostaje, nova dobija sljedeću verziju.
            $sameNumber = Invoice::where('organization_id', $source->organization_id)->where('partner_id', $partner->id)->where('direction', $direction)
                ->where('normalized_number', InvoiceNumber::normalize($p['number']))->where('fiscal_year', InvoiceNumber::fiscalYear($issue))
                ->where('type', $p['type'] ?? 'invoice')->orderByDesc('version')->first();
            if ($sameNumber && ! in_array($sameNumber->status, InvoiceStatus::CLOSED, true)) {
                $this->audit->record('invoice.erp_relinked', $sameNumber, ['erp_source_id' => $sameNumber->erp_source_id], ['erp_source_id' => $record->source_id], 'Isti broj pod novim ID-em u PANTHEON-u');
                $sameNumber->forceFill(['erp_source_id' => $record->source_id])->save();
                $invoice = $sameNumber;
            } elseif ($sameNumber) {
                $version = $sameNumber->version + 1;
            }
        }

        if (! $invoice) {
            if (! empty($p['cancelled'])) {
                return ['status' => 'mapped']; // stornirano u ERP-u, a u aplikaciji nikad nije postojalo
            }
            $invoice = Invoice::create([
                'organization_id' => $source->organization_id, 'partner_id' => $partner->id, 'direction' => $direction, 'type' => $p['type'] ?? 'invoice',
                'number' => (string) $p['number'], 'normalized_number' => InvoiceNumber::normalize($p['number']), 'fiscal_year' => InvoiceNumber::fiscalYear($issue),
                'issue_date' => $issue?->toDateString(), 'due_date' => $due?->toDateString(),
                'currency' => strtoupper($p['currency'] ?? 'BAM'), 'fx_rate' => isset($p['fx_rate']) ? (string) $p['fx_rate'] : null,
                'net_amount' => $this->part($p['net_amount'] ?? null, $isCredit), 'tax_amount' => $this->part($p['tax_amount'] ?? null, $isCredit),
                'gross_amount' => $gross, 'status' => $direction === 'receivable' ? InvoiceStatus::APPROVED : InvoiceStatus::RECEIVED,
                'is_probable' => false, 'version' => $version, 'lock_version' => 1, 'erp_source_id' => $record->source_id, 'erp_reconciled_at' => now(),
                'order_reference' => $p['order_reference'] ?? null, 'project' => $p['project'] ?? null, 'brand' => $p['brand'] ?? null,
            ]);
            $this->audit->record('invoice.created_from_erp', $invoice, null, $invoice->only(['number', 'partner_id', 'gross_amount', 'currency', 'direction']), 'PANTHEON '.$record->source_id);
            $this->linkReturns($source, $record, $invoice, $direction);

            return ['status' => 'mapped', 'type' => Invoice::class, 'id' => $invoice->id];
        }

        if (! empty($p['order_reference']) && $invoice->order_reference !== $p['order_reference'] && $invoice->erp_source_id !== null) {
            $this->audit->record('invoice.order_reference', $invoice, ['order_reference' => $invoice->order_reference], ['order_reference' => $p['order_reference']], 'PANTHEON '.$record->source_id);
            $invoice->forceFill(['order_reference' => $p['order_reference']])->save();
        }

        $status = 'mapped';
        $compare = [
            'gross_amount' => [Money::round((string) $invoice->gross_amount), Money::round($gross)],
            'currency' => [$invoice->currency, strtoupper($p['currency'] ?? $invoice->currency)],
            'due_date' => [$invoice->due_date?->toDateString(), $due?->toDateString() ?? $invoice->due_date?->toDateString()],
        ];
        if (! empty($p['cancelled']) && ! in_array($invoice->status, InvoiceStatus::CLOSED, true)) {
            $compare['status'] = [$invoice->status, 'storno'];
        }
        foreach ($compare as $field => [$app, $erp]) {
            if ($app !== $erp && ($app !== null || $erp !== null)) {
                $this->discrepancy($source, $record, $invoice, $field, $app, $erp);
                $status = 'discrepancy';
            }
        }
        if ($invoice->erp_source_id === null) {
            $invoice->forceFill(['erp_source_id' => $record->source_id])->save();
        }
        if ($status === 'mapped') {
            $invoice->forceFill(['erp_reconciled_at' => now()])->save();
        }

        return ['status' => $status, 'type' => Invoice::class, 'id' => $invoice->id];
    }

    public function mapOpenItem(ErpSource $source, ErpRecord $record): array
    {
        $p = $record->payload;
        if (empty($p['document_source_id']) || ! isset($p['remaining'])) {
            return ['status' => 'pending'];
        }
        $invoice = Invoice::where('organization_id', $source->organization_id)->where('erp_source_id', (string) $p['document_source_id'])->first();
        if (! $invoice) {
            return ['status' => 'pending']; // faktura još nije mapirana
        }
        $erpOpen = Money::fromMachine((string) $p['remaining']);
        if ($erpOpen === null) {
            return ['status' => 'pending'];
        }
        $appOpen = OpenAmount::of($invoice);
        if (Money::cmp(Money::abs(Money::sub($appOpen, $erpOpen)), '0.005') > 0) {
            $this->discrepancy($source, $record, $invoice, 'open_amount', Money::round($appOpen), Money::round($erpOpen));

            return ['status' => 'discrepancy', 'type' => Invoice::class, 'id' => $invoice->id];
        }
        $invoice->forceFill(['erp_reconciled_at' => ! empty($p['as_of']) ? Carbon::parse($p['as_of']) : now()])->save();

        return ['status' => 'mapped', 'type' => Invoice::class, 'id' => $invoice->id];
    }

    /** Dva PANTHEON partnera mogu biti ista firma (isti JIB); drugi se prepoznaje po zapisu koji je već mapiran na nju. */
    private function partner(ErpSource $source, string $sourceId): ?Partner
    {
        $partner = Partner::where('organization_id', $source->organization_id)->where('erp_source_id', $sourceId)->first();
        if ($partner) {
            return $partner;
        }
        $mappedId = ErpRecord::where('erp_source_id', $source->id)->where('entity', 'partner')->where('source_id', $sourceId)
            ->where('map_status', 'mapped')->whereNotNull('mapped_id')->latest('id')->value('mapped_id');

        return $mappedId ? Partner::where('organization_id', $source->organization_id)->find($mappedId) : null;
    }

    private function part(mixed $value, bool $isCredit): ?string
    {
        $amount = $value === null ? null : Money::fromMachine((string) $value);

        return $amount !== null && $isCredit ? Money::abs($amount) : $amount;
    }

    /**
     * Povrat je u ERP-u vezan na svoju fakturu, pa je umanjuje bez nagađanja. Redoslijed dolaska nije važan.
     * Radi se jednom: ako je neko raspodjelu kasnije stornirao, ne vraća se sama.
     */
    private function linkReturns(ErpSource $source, ErpRecord $record, Invoice $invoice, string $direction): void
    {
        if ($invoice->type === InvoiceType::CREDIT_NOTE) {
            $relatedId = $record->payload['related_source_id'] ?? null;
            $original = $relatedId ? $this->byErpId($source, (string) $relatedId, $direction) : null;
            if ($original) {
                $this->applyReturn($original, $invoice);
            }

            return;
        }
        $waiting = ErpRecord::where('erp_source_id', $source->id)->where('entity', $record->entity)
            ->where('payload->related_source_id', (string) $record->source_id)->distinct()->pluck('source_id');
        foreach ($waiting as $creditId) {
            $credit = $this->byErpId($source, (string) $creditId, $direction);
            if ($credit && $credit->type === InvoiceType::CREDIT_NOTE) {
                $this->applyReturn($invoice, $credit);
            }
        }
    }

    private function byErpId(ErpSource $source, string $sourceId, string $direction): ?Invoice
    {
        return Invoice::where('organization_id', $source->organization_id)->where('erp_source_id', $sourceId)->where('direction', $direction)->first();
    }

    private function applyReturn(Invoice $original, Invoice $credit): void
    {
        if ($original->partner_id !== $credit->partner_id || $original->currency !== $credit->currency || in_array($original->status, InvoiceStatus::CLOSED, true)) {
            return; // ostaje neraspoređeno odobrenje, vidi se na Kontrolama
        }
        if (Allocation::where('counter_invoice_id', $credit->id)->where('type', Allocation::TYPE_CREDIT_NOTE)->exists()) {
            return;
        }
        $credit->forceFill(['related_invoice_id' => $original->id])->save();
        $amount = Money::min((string) $credit->gross_amount, OpenAmount::of($original));
        if (Money::cmp($amount, '0') > 0) {
            $this->allocations->creditNote($original, $credit, $amount, null);
        }
    }

    private function discrepancy(ErpSource $source, ErpRecord $record, Invoice $invoice, string $field, ?string $app, ?string $erp): void
    {
        $exists = ErpDiscrepancy::where('subject_type', Invoice::class)->where('subject_id', $invoice->id)->where('field', $field)->where('status', 'open')
            ->where('erp_value', $erp)->exists();
        if ($exists) {
            return; // ista razlika je već prijavljena
        }
        ErpDiscrepancy::create([
            'erp_source_id' => $source->id, 'erp_record_id' => $record->id, 'subject_type' => Invoice::class, 'subject_id' => $invoice->id,
            'field' => $field, 'app_value' => $app, 'erp_value' => $erp,
        ]);
    }
}
