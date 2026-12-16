<?php

namespace App\Domain\Reconciliation;

use App\Domain\Audit\Audit;
use App\Domain\Invoices\AllocationService;
use App\Domain\Invoices\Exceptions\InvoiceRuleViolation;
use App\Domain\Invoices\InvoiceNumber;
use App\Domain\Invoices\InvoiceStatus;
use App\Domain\Invoices\OpenAmount;
use App\Domain\Money\Money;
use App\Domain\Partners\PartnerService;
use App\Domain\Settings\Settings;
use App\Models\Allocation;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Partner;
use App\Models\PartnerBankAccount;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Uparivanje uplata i isplata s fakturama (codex: referenca + partner + valuta + iznos → automatski; djelimično → prijedlog).
 * Radi samo nad eksternim transakcijama. Isti iznos na dvije fakture bez reference ostaje prijedlog: dvije jednake uplate su dvije.
 */
class PaymentMatcher
{
    public const STATUS_UNMATCHED = 'unmatched';

    public const STATUS_SUGGESTED = 'suggested';

    public const STATUS_MATCHED = 'matched';

    public const STATUS_PARTIAL = 'partially_matched';

    public const STATUS_IGNORED = 'ignored';

    /** Vrste transakcija koje nikad ne idu na fakture. */
    private const SKIP_KINDS = ['internal_transfer', 'fx_conversion', 'fx_revaluation', 'fee', 'interest', 'loan_drawdown', 'loan_principal', 'owner', 'payroll', 'payroll_contrib'];

    public function __construct(
        private readonly AllocationService $allocations,
        private readonly Settings $settings,
        private readonly Audit $audit,
    ) {}

    /**
     * Prolazi neuparene eksterne transakcije organizacije: jedinstven automatski kandidat se knjiži, ostalo dobija status prijedloga.
     *
     * @return array{auto_matched: int, suggested: int, unmatched: int, skipped: int}
     */
    public function run(Organization $organization, User $by, ?string $from = null): array
    {
        $result = ['auto_matched' => 0, 'suggested' => 0, 'unmatched' => 0, 'skipped' => 0];
        $query = Transaction::query()->where('organization_id', $organization->id)
            ->whereIn('match_status', [self::STATUS_UNMATCHED, self::STATUS_SUGGESTED])
            ->when($from, fn ($q) => $q->whereDate('booked_on', '>=', $from))
            ->orderBy('booked_on')->orderBy('id');

        foreach ($query->cursor() as $transaction) {
            if (! $this->isMatchable($transaction)) {
                $result['skipped']++;

                continue;
            }
            $candidates = $this->suggest($transaction);
            $auto = $candidates->filter(fn (MatchCandidate $c) => $c->isAutoEligible());
            if ($auto->count() === 1) {
                try {
                    $this->apply($transaction, $auto->first()->invoice, $auto->first()->amount, $by, 'automatski: '.implode(', ', $auto->first()->reasons));
                    $result['auto_matched']++;

                    continue;
                } catch (InvoiceRuleViolation) {
                    // pravilo ne dozvoljava: ostaje prijedlog
                }
            }
            $status = $candidates->isEmpty() ? self::STATUS_UNMATCHED : self::STATUS_SUGGESTED;
            if ($transaction->match_status !== $status) {
                $transaction->match_status = $status;
                $transaction->save();
            }
            $result[$candidates->isEmpty() ? 'unmatched' : 'suggested']++;
        }

        return $result;
    }

    public function isMatchable(Transaction $transaction): bool
    {
        if (in_array($transaction->match_status, [self::STATUS_MATCHED, self::STATUS_IGNORED], true)) {
            return false;
        }
        if ($transaction->kind !== null && in_array($transaction->kind, self::SKIP_KINDS, true)) {
            return false;
        }

        return ! Money::isZero($transaction->amount);
    }

    /**
     * Kandidati za jednu transakciju, najbolji prvi. Ne mijenja ništa.
     *
     * @return Collection<int, MatchCandidate>
     */
    public function suggest(Transaction $transaction): Collection
    {
        if (! $this->isMatchable($transaction)) {
            return collect();
        }
        $direction = Money::cmp($transaction->amount, '0') > 0 ? 'receivable' : 'payable';
        $remaining = $this->remainingCapacity($transaction);
        if (Money::cmp($remaining, '0') <= 0) {
            return collect();
        }
        $tolerance = (string) ($this->settings->get(Settings::AUTO_MATCH_TOLERANCE, $transaction->organization_id) ?? '0');
        $partner = $this->identifyPartner($transaction);
        $numbers = $this->numbersIn($transaction);

        $open = Invoice::query()->with('partner')
            ->where('organization_id', $transaction->organization_id)
            ->where('direction', $direction)
            ->whereNotIn('status', array_merge(InvoiceStatus::CLOSED, [InvoiceStatus::PAID, InvoiceStatus::RECONCILED]))
            ->when($partner === null && $numbers === [], fn ($q) => $q->whereRaw('1 = 0'))
            ->when($partner !== null && $numbers === [], fn ($q) => $q->where('partner_id', $partner->id))
            ->when($numbers !== [], fn ($q) => $q->where(fn ($w) => $w->whereIn('normalized_number', $numbers)->when($partner, fn ($p) => $p->orWhere('partner_id', $partner->id))))
            ->get();

        $candidates = [];
        foreach ($open as $invoice) {
            $openAmount = OpenAmount::of($invoice);
            if (Money::cmp($openAmount, '0') <= 0) {
                continue;
            }
            $reasons = [];
            $score = 0;
            $referenceMatched = in_array($invoice->normalized_number, $numbers, true);
            if ($referenceMatched) {
                $reasons[] = 'broj fakture u opisu';
                $score += 50;
            }
            $partnerMatched = $partner !== null && $partner->id === $invoice->partner_id;
            if ($partnerMatched) {
                $reasons[] = 'partner po računu ili nazivu';
                $score += 30;
            }
            if (! $referenceMatched && ! $partnerMatched) {
                continue;
            }
            $sameCurrency = $invoice->currency === $transaction->currency;
            if (! $sameCurrency) {
                $reasons[] = 'druga valuta ('.$invoice->currency.'): iznos potvrditi ručno';
            }
            $diff = Money::abs(Money::sub($openAmount, $remaining));
            $amountMatched = $sameCurrency && Money::cmp($diff, $tolerance) <= 0;
            $partial = false;
            $amount = $openAmount;
            if ($amountMatched) {
                $reasons[] = Money::isZero($diff) ? 'iznos jednak otvorenom' : 'iznos u toleranciji '.Money::format($tolerance, null);
                $score += 20;
                $amount = Money::min($openAmount, $remaining);
            } elseif ($sameCurrency && Money::cmp($remaining, $openAmount) < 0) {
                $partial = true;
                $amount = $remaining;
                $reasons[] = 'djelimična uplata ('.Money::format($remaining, null).' od '.Money::format($openAmount, null).')';
                $score += 5;
            } elseif ($sameCurrency) {
                $partial = true; // uplata veća od otvorenog: ostatak ide na drugu fakturu ili je preplata
                $amount = $openAmount;
                $reasons[] = 'uplata veća od otvorenog iznosa fakture';
                $score += 3;
            } else {
                $partial = true;
                $amount = $openAmount;
            }
            $candidates[] = new MatchCandidate($invoice, $amount, $score, $reasons, $referenceMatched, $partnerMatched, $amountMatched, $partial);
        }

        return collect($candidates)->sortByDesc(fn (MatchCandidate $c) => [$c->score, -$c->invoice->id])->values();
    }

    /** Ručno ili automatsko knjiženje: raspodjela + status transakcije. */
    public function apply(Transaction $transaction, Invoice $invoice, string $amount, User $by, ?string $note = null): Allocation
    {
        $allocation = Money::cmp($transaction->amount, '0') > 0 || $invoice->direction === 'payable'
            ? $this->allocations->allocatePayment($invoice, $transaction, $amount, $by, $note)
            : $this->allocations->refund($invoice, $transaction, $amount, $by, $note);
        $transaction->refresh();
        $remaining = $this->remainingCapacity($transaction);
        $transaction->match_status = Money::cmp($remaining, '0') <= 0 || $transaction->currency !== $invoice->currency ? self::STATUS_MATCHED : self::STATUS_PARTIAL;
        $transaction->save();

        return $allocation;
    }

    public function ignore(Transaction $transaction, User $by, string $reason): Transaction
    {
        $transaction->match_status = self::STATUS_IGNORED;
        $transaction->save();
        $this->audit->record('transaction.match_ignored', $transaction, null, ['reason' => $reason], $reason, $by->id);

        return $transaction;
    }

    /** Koliko transakcije još nije raspodijeljeno (ista valuta). */
    public function remainingCapacity(Transaction $transaction): string
    {
        $used = Allocation::query()->where('transaction_id', $transaction->id)
            ->whereIn('type', [Allocation::TYPE_PAYMENT, Allocation::TYPE_REFUND])->get()
            ->reduce(fn ($c, Allocation $a) => Money::add($c, $a->amount), '0');

        return Money::sub(Money::abs($transaction->amount), $used);
    }

    /** Partner po IBAN-u (potvrđen ili nepotvrđen račun), zatim po normalizovanom nazivu. */
    public function identifyPartner(Transaction $transaction): ?Partner
    {
        $iban = PartnerBankAccount::normalizeIban($transaction->counterparty_account);
        if ($iban !== null && $iban !== '') {
            $account = PartnerBankAccount::query()->whereHas('partner', fn ($q) => $q->where('organization_id', $transaction->organization_id))
                ->where(fn ($q) => $q->where('iban', $iban)->orWhere('account_number', $iban))
                ->whereIn('status', ['verified', 'unverified'])->orderByRaw("case when status = 'verified' then 0 else 1 end")->first();
            if ($account) {
                return $account->partner;
            }
        }
        $name = $transaction->counterparty_name ? PartnerService::normalizeName($transaction->counterparty_name) : '';
        if ($name === '') {
            return null;
        }
        $partners = Partner::query()->where('organization_id', $transaction->organization_id)->get(['id', 'name', 'normalized_name']);
        $exact = $partners->first(fn ($p) => PartnerService::normalizeName($p->normalized_name ?: $p->name) === $name);
        if ($exact) {
            return $exact;
        }
        // Prefiks bez pravnog oblika: „apoteka zdravlje d o o tuzla“ ~ „apoteka zdravlje“
        $stripped = fn (string $s) => trim(preg_replace('/\b(d ?o ?o|a ?d|s ?p|obrt|gmbh|ltd|llc|demo kupac|demo dobavljac|demo kurir)\b/', ' ', $s) ?? $s);
        $needle = $stripped($name);
        $byPrefix = $partners->filter(fn ($p) => ($h = $stripped(PartnerService::normalizeName($p->normalized_name ?: $p->name))) !== '' && (str_starts_with($needle, $h) || str_starts_with($h, $needle)));

        return $byPrefix->count() === 1 ? $byPrefix->first() : null;
    }

    /**
     * Normalizovani brojevi faktura koje opis ili referenca mogu sadržavati (prozori od 1 do 4 segmenta).
     *
     * @return list<string>
     */
    public function numbersIn(Transaction $transaction): array
    {
        $text = trim(($transaction->reference ?? '').' '.($transaction->description ?? ''));
        if ($text === '') {
            return [];
        }
        $tokens = preg_split('/[\s\/\-_.,:;\\\\]+/u', mb_strtoupper($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $found = [];
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            for ($len = 1; $len <= 4 && $i + $len <= $n; $len++) {
                $norm = InvoiceNumber::normalize(implode(' ', array_slice($tokens, $i, $len)));
                if ($norm !== '' && preg_match('/\d/', $norm)) {
                    $found[$norm] = true;
                }
            }
        }

        return array_keys($found);
    }
}
