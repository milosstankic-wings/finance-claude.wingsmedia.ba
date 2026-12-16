<?php

namespace App\Domain\Invoices;

use App\Domain\Audit\Audit;
use App\Domain\Invoices\Exceptions\InvoiceRuleViolation;
use App\Domain\Money\Money;
use App\Models\Allocation;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Raspodjele plaćanja i faktura više-prema-više: uplate, avansi, povrati, knjižna odobrenja, kompenzacije, storna.
 * Odobrenje umanjuje obavezu, ali ne stvara bankovni priliv; plaćeno nastaje samo iz povezane transakcije ili gotovine.
 */
class AllocationService
{
    public function __construct(
        private readonly Audit $audit,
        private readonly InvoiceService $invoices,
    ) {}

    /** Uplata/isplata po izvodu na fakturu. Preplata samo uz izričitu oznaku (note = overpayment). */
    public function allocatePayment(Invoice $invoice, Transaction $transaction, string $amount, User $by, ?string $note = null): Allocation
    {
        $amount = $this->positive($amount);
        $this->assertNotClosed($invoice);
        $open = OpenAmount::of($invoice);
        $isOverpayment = $note === config('invoices.overpayment_note');
        if (Money::cmp($amount, $open) > 0 && ! $isOverpayment) {
            throw new InvoiceRuleViolation(sprintf('Iznos %s prelazi otvoreni iznos %s. Preplata mora biti izričito označena.',
                Money::format($amount, $invoice->currency), Money::format($open, $invoice->currency)));
        }
        $this->assertTransactionCapacity($transaction, $amount, $invoice);

        [$fxRate, $fxNote] = $this->fx($invoice, $transaction);

        return $this->store($invoice, Allocation::TYPE_PAYMENT, $amount, $by, [
            'transaction_id' => $transaction->id, 'fx_rate' => $fxRate, 'note' => trim(($note ?? '').' '.$fxNote) ?: null,
        ]);
    }

    /** Primjena neiskorišćenog avansa (predračun ili avansna faktura) na konačnu fakturu. */
    public function applyAdvance(Invoice $final, Invoice $advance, string $amount, User $by): Allocation
    {
        $amount = $this->positive($amount);
        $this->assertNotClosed($final);
        if (! in_array($advance->type, InvoiceType::ADVANCE_SOURCE_TYPES, true)) {
            throw new InvoiceRuleViolation('Avans se može primijeniti samo iz predračuna ili avansne fakture.');
        }
        if ($advance->partner_id !== $final->partner_id) {
            throw new InvoiceRuleViolation('Avans i konačna faktura moraju biti od istog partnera.');
        }
        if ($advance->currency !== $final->currency) {
            throw new InvoiceRuleViolation('Avans i konačna faktura moraju biti u istoj valuti.');
        }
        $unused = OpenAmount::unusedAdvance($advance);
        if (Money::cmp($amount, $unused) > 0) {
            throw new InvoiceRuleViolation(sprintf('Neiskorišćeni avans je %s, traženo %s.', Money::format($unused, $advance->currency), Money::format($amount, $advance->currency)));
        }
        $open = OpenAmount::of($final);
        if (Money::cmp($amount, $open) > 0) {
            throw new InvoiceRuleViolation(sprintf('Primjena avansa %s prelazi otvoreni iznos konačne fakture %s.', Money::format($amount, $final->currency), Money::format($open, $final->currency)));
        }

        return $this->store($final, Allocation::TYPE_ADVANCE_APPLIED, $amount, $by, ['counter_invoice_id' => $advance->id]);
    }

    /** Primijeni sav neiskorišćeni avans s povezanog predračuna/avansne fakture (related_invoice_id) na konačnu. */
    public function applyRelatedAdvances(Invoice $final, User $by): array
    {
        $allocations = [];
        $sources = Invoice::query()
            ->where(fn ($q) => $q->whereKey($final->related_invoice_id)->orWhere('related_invoice_id', $final->related_invoice_id))
            ->whereIn('type', InvoiceType::ADVANCE_SOURCE_TYPES)
            ->whereNotIn('status', InvoiceStatus::CLOSED)
            ->get();
        foreach ($sources as $source) {
            $unused = OpenAmount::unusedAdvance($source);
            $open = OpenAmount::of($final);
            $amount = Money::min($unused, $open);
            if (Money::cmp($amount, '0') > 0) {
                $allocations[] = $this->applyAdvance($final, $source, $amount, $by);
            }
        }

        return $allocations;
    }

    /** Povrat novca (npr. povrat avansa) ponovo otvara odgovarajući iznos. */
    public function refund(Invoice $invoice, Transaction $transaction, string $amount, User $by, ?string $note = null): Allocation
    {
        $amount = $this->positive($amount);
        $paid = OpenAmount::paid($invoice);
        if (Money::cmp($amount, $paid) > 0) {
            throw new InvoiceRuleViolation(sprintf('Povrat %s prelazi plaćeni iznos %s.', Money::format($amount, $invoice->currency), Money::format($paid, $invoice->currency)));
        }
        [$fxRate, $fxNote] = $this->fx($invoice, $transaction);

        return $this->store($invoice, Allocation::TYPE_REFUND, $amount, $by, [
            'transaction_id' => $transaction->id, 'fx_rate' => $fxRate, 'note' => trim(($note ?? '').' '.$fxNote) ?: null,
        ]);
    }

    /** Knjižno odobrenje umanjuje obavezu, bez bankovnog toka. */
    public function creditNote(Invoice $invoice, Invoice $creditNote, string $amount, User $by): Allocation
    {
        $amount = $this->positive($amount);
        if ($creditNote->type !== InvoiceType::CREDIT_NOTE) {
            throw new InvoiceRuleViolation('Dokument nije knjižno odobrenje.');
        }
        if ($creditNote->partner_id !== $invoice->partner_id || $creditNote->currency !== $invoice->currency) {
            throw new InvoiceRuleViolation('Knjižno odobrenje mora biti od istog partnera i u istoj valuti.');
        }
        $this->assertNotClosed($invoice);
        $alreadyUsed = Allocation::query()->where('counter_invoice_id', $creditNote->id)->where('type', Allocation::TYPE_CREDIT_NOTE)->get()
            ->reduce(fn ($c, Allocation $a) => Money::add($c, $a->amount), '0');
        $available = Money::sub($creditNote->gross_amount, $alreadyUsed);
        if (Money::cmp($amount, $available) > 0) {
            throw new InvoiceRuleViolation(sprintf('Raspoloživo iz knjižnog odobrenja je %s.', Money::format($available, $invoice->currency)));
        }
        if (Money::cmp($amount, OpenAmount::of($invoice)) > 0) {
            throw new InvoiceRuleViolation('Knjižno odobrenje prelazi otvoreni iznos fakture.');
        }

        return $this->store($invoice, Allocation::TYPE_CREDIT_NOTE, $amount, $by, ['counter_invoice_id' => $creditNote->id]);
    }

    /** Kompenzacija: ulazna i izlazna faktura istog partnera se prebijaju, bez bankovnog toka. */
    public function offset(Invoice $payable, Invoice $receivable, string $amount, User $by): array
    {
        $amount = $this->positive($amount);
        if ($payable->partner_id !== $receivable->partner_id || $payable->currency !== $receivable->currency) {
            throw new InvoiceRuleViolation('Kompenzacija je moguća samo između faktura istog partnera u istoj valuti.');
        }
        if ($payable->direction === $receivable->direction) {
            throw new InvoiceRuleViolation('Kompenzacija traži jednu ulaznu i jednu izlaznu fakturu.');
        }
        $max = Money::min(OpenAmount::of($payable), OpenAmount::of($receivable));
        if (Money::cmp($amount, $max) > 0) {
            throw new InvoiceRuleViolation(sprintf('Kompenzacija najviše %s.', Money::format($max, $payable->currency)));
        }

        return DB::transaction(fn () => [
            $this->store($payable, Allocation::TYPE_OFFSET, $amount, $by, ['counter_invoice_id' => $receivable->id]),
            $this->store($receivable, Allocation::TYPE_OFFSET, $amount, $by, ['counter_invoice_id' => $payable->id]),
        ]);
    }

    /** Dokumentovana gotovina (codex 4.1.7). */
    public function cash(Invoice $invoice, string $amount, User $by, string $evidence): Allocation
    {
        $amount = $this->positive($amount);
        if (trim($evidence) === '') {
            throw new InvoiceRuleViolation('Gotovinsko plaćanje traži dokaz (broj blagajničkog dokumenta).');
        }
        if (Money::cmp($amount, OpenAmount::of($invoice)) > 0) {
            throw new InvoiceRuleViolation('Gotovina prelazi otvoreni iznos.');
        }

        return $this->store($invoice, Allocation::TYPE_CASH, $amount, $by, ['note' => $evidence]);
    }

    /** Storno raspodjele: nova raspodjela s negativnim iznosom, original ostaje. */
    public function reverse(Allocation $allocation, User $by, string $reason): Allocation
    {
        if (trim($reason) === '') {
            throw new InvoiceRuleViolation('Storno traži razlog.');
        }
        if ($allocation->isReversal()) {
            throw new InvoiceRuleViolation('Storno se ne može stornirati; napravi novu raspodjelu.');
        }
        if (Allocation::query()->where('reverses_allocation_id', $allocation->id)->exists()) {
            throw new InvoiceRuleViolation('Ova raspodjela je već stornirana.');
        }
        $invoice = $allocation->invoice;

        return DB::transaction(function () use ($allocation, $invoice, $by, $reason) {
            $reversal = Allocation::create([
                'invoice_id' => $allocation->invoice_id, 'type' => $allocation->type, 'transaction_id' => $allocation->transaction_id,
                'counter_invoice_id' => $allocation->counter_invoice_id, 'amount' => Money::neg($allocation->amount), 'currency' => $allocation->currency,
                'fx_rate' => $allocation->fx_rate, 'reverses_allocation_id' => $allocation->id, 'note' => 'Storno: '.$reason, 'created_by' => $by->id,
            ]);
            $this->audit->record('allocation.reversed', $reversal, $allocation->only(['type', 'amount']), $reversal->only(['type', 'amount']), $reason, $by->id);
            $this->invoices->refreshPaymentStatus($invoice, $by);
            if ($allocation->type === Allocation::TYPE_ADVANCE_APPLIED && $allocation->counter_invoice_id) {
                $this->invoices->refreshPaymentStatus(Invoice::find($allocation->counter_invoice_id), $by);
            }

            return $reversal;
        });
    }

    /** @param array<string, mixed> $extra */
    private function store(Invoice $invoice, string $type, string $amount, User $by, array $extra = []): Allocation
    {
        return DB::transaction(function () use ($invoice, $type, $amount, $by, $extra) {
            $allocation = Allocation::create(array_merge([
                'invoice_id' => $invoice->id, 'type' => $type, 'amount' => $amount, 'currency' => $invoice->currency, 'created_by' => $by->id,
            ], $extra));
            $this->audit->record('allocation.created', $allocation, null, $allocation->only(['invoice_id', 'type', 'amount', 'currency', 'transaction_id', 'counter_invoice_id']), null, $by->id);
            $this->invoices->refreshPaymentStatus($invoice, $by);
            if (! empty($extra['counter_invoice_id']) && $type === Allocation::TYPE_ADVANCE_APPLIED) {
                $this->invoices->refreshPaymentStatus(Invoice::find($extra['counter_invoice_id']), $by);
            }

            return $allocation;
        });
    }

    private function positive(string $amount): string
    {
        // Kanonski zapis iz baze/koda („3000.0000“) ide direktno; korisnički unos („3.000,00“) kroz parser.
        $parsed = preg_match('/^-?\d+(\.\d+)?$/', trim($amount)) ? bcadd(trim($amount), '0', Money::SCALE) : Money::parse($amount);
        if ($parsed === null || Money::cmp($parsed, '0') <= 0) {
            throw new InvoiceRuleViolation('Iznos raspodjele mora biti pozitivan i čitljiv.');
        }

        return $parsed;
    }

    private function assertNotClosed(Invoice $invoice): void
    {
        if (in_array($invoice->status, InvoiceStatus::CLOSED, true)) {
            throw new InvoiceRuleViolation('Faktura je '.InvoiceStatus::label($invoice->status).' i ne prima raspodjele.');
        }
    }

    /** Zbir raspodjela jedne transakcije ne smije preći njen iznos (u valuti transakcije). */
    private function assertTransactionCapacity(Transaction $transaction, string $amount, Invoice $invoice): void
    {
        if ($transaction->currency !== $invoice->currency) {
            return; // različite valute: kapacitet se provjerava ručno, kurs je zabilježen na raspodjeli
        }
        $used = Allocation::query()->where('transaction_id', $transaction->id)->whereIn('type', [Allocation::TYPE_PAYMENT, Allocation::TYPE_REFUND])->get()
            ->reduce(fn ($c, Allocation $a) => Money::add($c, $a->amount), '0');
        $capacity = Money::abs($transaction->amount);
        if (Money::cmp(Money::add($used, $amount), $capacity) > 0) {
            throw new InvoiceRuleViolation(sprintf('Transakcija od %s je već raspodijeljena %s; nema prostora za %s.',
                Money::format($capacity, $transaction->currency), Money::format($used, $transaction->currency), Money::format($amount, $transaction->currency)));
        }
    }

    /** @return array{0: ?string, 1: string} */
    private function fx(Invoice $invoice, Transaction $transaction): array
    {
        if ($transaction->currency === $invoice->currency) {
            return [null, ''];
        }
        if ($transaction->fx_rate !== null) {
            return [$transaction->fx_rate, 'Kurs iz transakcije '.$transaction->fx_rate];
        }

        return [null, 'Valuta transakcije '.$transaction->currency.' ≠ '.$invoice->currency.', kurs nepoznat: provjeriti'];
    }
}
