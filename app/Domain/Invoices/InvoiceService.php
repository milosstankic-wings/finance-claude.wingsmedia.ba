<?php

namespace App\Domain\Invoices;

use App\Domain\Audit\Audit;
use App\Domain\Invoices\Exceptions\ConcurrentModification;
use App\Domain\Invoices\Exceptions\FourEyesViolation;
use App\Domain\Invoices\Exceptions\InvalidTransition;
use App\Domain\Invoices\Exceptions\InvoiceRuleViolation;
use App\Domain\Money\Money;
use App\Domain\Settings\Settings;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceStatusHistory;
use App\Models\Organization;
use App\Models\Partner;
use App\Models\PartnerBankAccount;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Životni ciklus obaveze: Zaprimljeno → Prepoznato → Provjereno → Čeka odobrenje → Odobreno → Planirano → Djelimično → Plaćeno → Usklađeno.
 * Svaki prelaz: istorija statusa + revizija. Četiri oka na odobrenju. Optimistički lock na svakom prelazu.
 */
class InvoiceService
{
    public function __construct(
        private readonly Audit $audit,
        private readonly Settings $settings,
    ) {}

    /**
     * @param  array<string, mixed>  $data  organization_id, partner_id, direction, type, number, currency, gross_amount, issue_date?, due_date?,
     *                                      delivery_date?, net_amount?, tax_amount?, discount_amount?, shipping_amount?, document_id?, related_invoice_id?,
     *                                      order_reference?, project?, brand?, payment_reference?, partner_bank_account_id?, is_probable?, fx_rate?,
     *                                      lines? (list of: name, quantity, unit_price, amount, unit?, supplier_code?, ean?, sku?, discount_pct?, tax_rate?, brand?)
     */
    public function create(array $data, User $by): Invoice
    {
        $organization = Organization::findOrFail($data['organization_id']);
        $partner = Partner::findOrFail($data['partner_id']);

        if ($partner->organization_id !== $organization->id) {
            throw new InvoiceRuleViolation('Partner ne pripada ovoj organizaciji.');
        }
        if ($organization->tax_id !== null && $partner->tax_id !== null && $organization->tax_id === $partner->tax_id) {
            throw new InvoiceRuleViolation('Izdavalac i primalac su isti: Wings Media ne može biti sopstveni dobavljač ni kupac.');
        }
        $gross = Money::parse((string) ($data['gross_amount'] ?? ''));
        if ($gross === null) {
            throw new InvoiceRuleViolation('Ukupan iznos nije čitljiv. Nepoznato ostaje prazno, ne nula.');
        }
        $issueDate = isset($data['issue_date']) ? Carbon::parse($data['issue_date']) : null;
        $type = $data['type'] ?? InvoiceType::INVOICE;
        $lines = $data['lines'] ?? [];
        unset($data['lines']);

        return DB::transaction(function () use ($data, $by, $gross, $issueDate, $type, $lines) {
            $invoice = new Invoice(array_merge($data, [
                'type' => $type,
                'gross_amount' => $gross,
                'normalized_number' => InvoiceNumber::normalize($data['number'] ?? ''),
                'fiscal_year' => $data['fiscal_year'] ?? InvoiceNumber::fiscalYear($issueDate),
                'status' => ! empty($data['document_id']) ? InvoiceStatus::RECOGNIZED : InvoiceStatus::RECEIVED,
                'entered_by' => $by->id,
                'version' => $data['version'] ?? 1,
                'lock_version' => 1,
            ]));
            $invoice->save();

            foreach (array_values($lines) as $i => $line) {
                $invoice->lines()->save(new InvoiceLine(array_merge($line, ['line_no' => $line['line_no'] ?? $i + 1])));
            }
            if ($lines !== [] && ! array_key_exists('lines_complete', $data)) {
                $invoice->lines_complete = true;
                $invoice->save();
            }

            $this->checkSums($invoice);

            InvoiceStatusHistory::create([
                'invoice_id' => $invoice->id, 'from_status' => null, 'to_status' => $invoice->status, 'user_id' => $by->id,
                'reason' => 'Unos', 'created_at' => now(),
            ]);
            $this->audit->record('invoice.created', $invoice, null, $invoice->only(['number', 'partner_id', 'gross_amount', 'currency', 'type', 'status']), null, $by->id);

            return $invoice->fresh();
        });
    }

    /**
     * Zbir stavki − popust + porez + dostava = ukupno, po zaokruživanju valute. Razlika se upisuje u sum_mismatch_note i blokira
     * verifikaciju dok se ne objasni. Bez stavki (potvrda zaglavlja dok stavke čekaju) nema provjere.
     */
    public function checkSums(Invoice $invoice): bool
    {
        $lines = $invoice->lines()->get();
        if ($lines->isEmpty()) {
            return true;
        }
        $decimals = config('invoices.currency_decimals.'.$invoice->currency, 2);
        $linesSum = $lines->reduce(fn ($carry, InvoiceLine $l) => Money::add($carry, $l->amount), '0');
        $expected = Money::add(Money::sub($linesSum, $invoice->discount_amount), $invoice->tax_amount, $invoice->shipping_amount);
        $expectedRounded = Money::round($expected, $decimals);
        $grossRounded = Money::round($invoice->gross_amount, $decimals);

        if (Money::cmp($expectedRounded, $grossRounded) !== 0) {
            $invoice->sum_mismatch_note = sprintf('Zbir stavki %s − popust %s + porez %s + dostava %s = %s, a ukupno je %s. Razlika %s.',
                Money::format($linesSum, $invoice->currency), Money::format($invoice->discount_amount ?? '0', $invoice->currency),
                Money::format($invoice->tax_amount ?? '0', $invoice->currency), Money::format($invoice->shipping_amount ?? '0', $invoice->currency),
                Money::format($expectedRounded, $invoice->currency), Money::format($grossRounded, $invoice->currency),
                Money::format(Money::sub($grossRounded, $expectedRounded), $invoice->currency));
            $invoice->save();

            return false;
        }
        if ($invoice->sum_mismatch_note !== null && ! str_starts_with($invoice->sum_mismatch_note, 'Objašnjeno:')) {
            $invoice->sum_mismatch_note = null;
            $invoice->save();
        }

        return true;
    }

    public function recognize(Invoice $invoice, User $by): Invoice
    {
        return $this->transition($invoice, InvoiceStatus::RECOGNIZED, $by, 'Polja prepoznata');
    }

    /** Ena potvrđuje polja. Razlika u zbiru traži objašnjenje; promjena računa dobavljača blokira do nezavisne provjere. */
    public function verify(Invoice $invoice, User $by, ?string $reason = null): Invoice
    {
        $this->assertTransition($invoice, InvoiceStatus::VERIFIED);

        if ($invoice->sum_mismatch_note !== null && ! str_starts_with($invoice->sum_mismatch_note, 'Objašnjeno:')) {
            if (trim((string) $reason) === '') {
                throw new InvoiceRuleViolation('Zbir stavki se ne slaže s ukupnim iznosom. Objasni razliku prije potvrde: '.$invoice->sum_mismatch_note);
            }
            $invoice->sum_mismatch_note = 'Objašnjeno: '.$reason.' | '.$invoice->sum_mismatch_note;
        }
        $this->assertBankAccountVerified($invoice);

        return $this->transition($invoice, InvoiceStatus::VERIFIED, $by, $reason, ['verified_by' => $by->id, 'verified_at' => now(), 'sum_mismatch_note' => $invoice->sum_mismatch_note]);
    }

    /** Ako postoji prag i obaveza je ispod njega, odobrava se bez direktora; podrazumijevano (null) sve traže odobrenje. */
    public function submitForApproval(Invoice $invoice, User $by): Invoice
    {
        if (! $this->requiresApproval($invoice)) {
            return $this->transition($invoice, InvoiceStatus::APPROVED, $by, 'Ispod praga odobrenja (automatski)', ['approved_by' => null, 'approved_at' => now()]);
        }

        return $this->transition($invoice, InvoiceStatus::AWAITING_APPROVAL, $by, null);
    }

    /** Miloš odobrava obavezu. Četiri oka: ne može ni onaj ko je unio ni onaj ko je provjerio. */
    public function approve(Invoice $invoice, User $by, ?string $reason = null): Invoice
    {
        $this->assertTransition($invoice, InvoiceStatus::APPROVED);
        if ($by->id === $invoice->entered_by || $by->id === $invoice->verified_by) {
            throw new FourEyesViolation('Osoba koja je unijela ili provjerila fakturu ne može je odobriti.');
        }
        $this->assertBankAccountVerified($invoice);

        return $this->transition($invoice, InvoiceStatus::APPROVED, $by, $reason, ['approved_by' => $by->id, 'approved_at' => now(), 'is_probable' => false]);
    }

    public function reject(Invoice $invoice, User $by, string $reason): Invoice
    {
        if (trim($reason) === '') {
            throw new InvoiceRuleViolation('Odbijanje traži razlog.');
        }

        return $this->transition($invoice, InvoiceStatus::REJECTED, $by, $reason);
    }

    public function markDuplicate(Invoice $invoice, User $by, Invoice $original): Invoice
    {
        return $this->transition($invoice, InvoiceStatus::DUPLICATE, $by, 'Duplikat fakture #'.$original->id.' ('.$original->number.')');
    }

    /**
     * Storno: original ostaje sa cancelled_at. Ako je data ispravka, nastaje novi red s istim ključem i version+1 (codex 8).
     *
     * @param  array<string, mixed>|null  $correction  ista polja kao za create (bez organization_id/partner_id/number ako se ne mijenjaju)
     */
    public function cancel(Invoice $invoice, User $by, string $reason, ?array $correction = null): Invoice
    {
        if (trim($reason) === '') {
            throw new InvoiceRuleViolation('Storno traži razlog.');
        }
        $this->assertTransition($invoice, InvoiceStatus::CANCELLED);

        return DB::transaction(function () use ($invoice, $by, $reason, $correction) {
            $this->transition($invoice, InvoiceStatus::CANCELLED, $by, $reason, ['cancelled_at' => now(), 'cancel_reason' => $reason]);
            if ($correction === null) {
                return $invoice;
            }
            $base = $invoice->only(['organization_id', 'partner_id', 'direction', 'type', 'number', 'issue_date', 'delivery_date', 'due_date', 'currency',
                'fx_rate', 'net_amount', 'tax_amount', 'discount_amount', 'shipping_amount', 'gross_amount', 'related_invoice_id', 'order_reference',
                'project', 'brand', 'payment_reference', 'partner_bank_account_id', 'document_id', 'fiscal_year']);
            $maxVersion = (int) Invoice::query()->where('organization_id', $invoice->organization_id)->where('partner_id', $invoice->partner_id)
                ->where('normalized_number', $invoice->normalized_number)->where('fiscal_year', $invoice->fiscal_year)->where('type', $invoice->type)->max('version');

            return $this->create(array_merge($base, $correction, ['version' => $maxVersion + 1, 'corrects_invoice_id' => $invoice->id]), $by);
        });
    }

    public function markPaymentPlanned(Invoice $invoice, User $by, ?string $reason = null): Invoice
    {
        return $this->transition($invoice, InvoiceStatus::PAYMENT_PLANNED, $by, $reason);
    }

    /** Plaćeno samo na osnovu povezanog izvršenja (raspodjela), nikad ručno (codex 4.1.7). */
    public function refreshPaymentStatus(Invoice $invoice, ?User $by = null): Invoice
    {
        $invoice->refresh();
        if (! in_array($invoice->status, [...InvoiceStatus::OPEN_FOR_PAYMENT, InvoiceStatus::PAID, InvoiceStatus::RECONCILED], true)) {
            return $invoice;
        }
        $open = OpenAmount::of($invoice);
        $paid = OpenAmount::paid($invoice);
        $target = match (true) {
            Money::cmp($open, '0') <= 0 => InvoiceStatus::PAID,
            Money::cmp($paid, '0') > 0 || Money::cmp($open, $invoice->gross_amount) < 0 => InvoiceStatus::PARTIALLY_PAID,
            default => InvoiceStatus::APPROVED,
        };
        if ($target === $invoice->status || ($invoice->status === InvoiceStatus::RECONCILED && $target === InvoiceStatus::PAID)) {
            return $invoice;
        }
        if ($invoice->status === InvoiceStatus::PAYMENT_PLANNED && $target === InvoiceStatus::APPROVED) {
            return $invoice;
        }

        return $this->transition($invoice, $target, $by, 'Prema raspodjelama: otvoreno '.Money::format($open, $invoice->currency));
    }

    /** Knjigovođa potvrđuje da je faktura proknjižena i usaglašena s PANTHEON-om. */
    public function markReconciled(Invoice $invoice, User $by, ?string $erpSourceId = null): Invoice
    {
        return $this->transition($invoice, InvoiceStatus::RECONCILED, $by, 'Usklađeno s knjigovodstvom', [
            'erp_reconciled_at' => now(), 'erp_source_id' => $erpSourceId ?? $invoice->erp_source_id,
        ]);
    }

    public function requiresApproval(Invoice $invoice): bool
    {
        $threshold = $this->settings->get(Settings::APPROVAL_THRESHOLD_BAM, $invoice->organization_id);
        if ($threshold === null) {
            return true;
        }
        $amountBam = $invoice->currency === 'BAM' ? $invoice->gross_amount
            : ($invoice->fx_rate ? Money::mul($invoice->gross_amount, $invoice->fx_rate) : null);
        if ($amountBam === null) {
            return true; // bez poznatog kursa: ne pretpostavljamo da je ispod praga
        }

        return Money::cmp($amountBam, (string) $threshold) >= 0;
    }

    private function assertTransition(Invoice $invoice, string $to): void
    {
        if (! InvoiceStatus::canTransition($invoice->status, $to)) {
            throw InvalidTransition::between($invoice->status, $to);
        }
    }

    private function assertBankAccountVerified(Invoice $invoice): void
    {
        if ($invoice->partner_bank_account_id === null) {
            return;
        }
        $account = PartnerBankAccount::find($invoice->partner_bank_account_id);
        if ($account === null || $account->status === PartnerBankAccount::STATUS_VERIFIED) {
            return;
        }
        $hadVerified = PartnerBankAccount::query()->where('partner_id', $invoice->partner_id)
            ->whereIn('status', [PartnerBankAccount::STATUS_VERIFIED, PartnerBankAccount::STATUS_REPLACED])->exists();
        if ($hadVerified) {
            throw new InvoiceRuleViolation('Račun dobavljača na fakturi se razlikuje od provjerenog računa. Nezavisna provjera novog računa je obavezna prije potvrde i odobrenja.');
        }
    }

    /**
     * Jedini put za promjenu statusa: provjera mape, optimistički lock (UPDATE ... WHERE lock_version = ?), istorija, revizija.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function transition(Invoice $invoice, string $to, ?User $by, ?string $reason = null, array $attributes = []): Invoice
    {
        $from = $invoice->status;
        $this->assertTransition($invoice, $to);

        return DB::transaction(function () use ($invoice, $from, $to, $by, $reason, $attributes) {
            $affected = Invoice::query()->whereKey($invoice->id)
                ->where('lock_version', $invoice->lock_version)
                ->where('status', $from)
                ->update(array_merge($attributes, ['status' => $to, 'lock_version' => $invoice->lock_version + 1, 'updated_at' => now()]));
            if ($affected !== 1) {
                throw ConcurrentModification::forInvoice($invoice->id);
            }
            InvoiceStatusHistory::create([
                'invoice_id' => $invoice->id, 'from_status' => $from, 'to_status' => $to, 'user_id' => $by?->id, 'reason' => $reason, 'created_at' => now(),
            ]);
            $this->audit->record('invoice.status.'.$to, $invoice, ['status' => $from], array_merge(['status' => $to], $attributes), $reason, $by?->id);
            $invoice->refresh();

            return $invoice;
        });
    }
}
