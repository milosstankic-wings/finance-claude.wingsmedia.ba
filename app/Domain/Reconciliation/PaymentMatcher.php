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
use Illuminate\Support\Facades\DB;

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

    /** @var array<int, list<array{partner: Partner, name: string, stripped: string}>> partneri po organizaciji, normalizovani jednom */
    private array $partnerIndex = [];

    /** @var array<int, array<string, ?Partner>> */
    private array $partnerByName = [];

    /** @var array<int, array<string, int>> u koliko se naziva partnera riječ pojavljuje */
    private array $wordCounts = [];

    /** @var array<int, array<string, ?int>>|null račun uplatioca → partner iz ranijih uparivanja */
    private ?array $knownAccounts = null;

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
        // Račun uplatioca se uči iz uparivanja, pa kasnija uplata može otkriti čija je ranija: ponavlja se dok ima novih.
        $matched = 0;
        for ($pass = 1; $pass <= 5; $pass++) {
            $result = $this->pass($organization, $by, $from);
            $matched += $result['auto_matched'];
            if ($result['auto_matched'] === 0) {
                break;
            }
        }

        return ['auto_matched' => $matched] + $result;
    }

    /** @return array{auto_matched: int, suggested: int, unmatched: int, skipped: int} */
    private function pass(Organization $organization, User $by, ?string $from): array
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
            $group = $auto->count() === 1 ? $auto : $this->fullyCoveredGroup($transaction, $candidates);
            if ($group->isNotEmpty()) {
                try {
                    DB::transaction(function () use ($transaction, $group, $by) {
                        foreach ($group as $c) {
                            $this->apply($transaction, $c->invoice, $c->amount, $by, 'automatski: '.implode(', ', $c->reasons).($group->count() > 1 ? ', zbir '.$group->count().' navedenih faktura jednak uplati' : ''));
                        }
                    });
                    $result['auto_matched']++;

                    continue;
                } catch (InvoiceRuleViolation) {
                    // pravilo ne dozvoljava: ostaje prijedlog
                    $transaction->refresh();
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
        $shortNumbers = $this->shortNumbersIn($transaction);
        $year = (int) $transaction->booked_on->format('y');
        $namesOtherYear = $this->namesOnlyEarlierYears($numbers, $year);
        $orders = $this->orderNumbers($numbers);
        $byNumber = fn ($q) => $q->whereIn('normalized_number', $numbers)->when($orders !== [], function ($o) use ($orders) {
            foreach ($orders as $order) {
                $o->orWhere('order_reference', 'like', '%'.$order.'%');
            }
        });
        $partnerByWord = false;
        if ($partner === null && $numbers !== []) {
            // Naziv na izvodu je drugačiji, ali pun broj fakture ili predračuna vodi do partnera s kojim dijeli rijetku riječ.
            $named = Invoice::query()->with('partner')->where('organization_id', $transaction->organization_id)->where('direction', $direction)->where($byNumber)->get()
                ->pluck('partner')->filter(fn ($p) => $p && $this->sharesRareWord($transaction, $p))->unique('id');
            if ($named->count() === 1) {
                $partner = $named->first();
                $partnerByWord = true;
            }
        }

        $open = Invoice::query()->with('partner')
            ->where('organization_id', $transaction->organization_id)
            ->where('direction', $direction)
            ->whereNotIn('status', array_merge(InvoiceStatus::CLOSED, [InvoiceStatus::PAID, InvoiceStatus::RECONCILED]))
            ->when($partner === null && $numbers === [], fn ($q) => $q->whereRaw('1 = 0'))
            ->when($partner !== null && $numbers === [], fn ($q) => $q->where('partner_id', $partner->id))
            ->when($numbers !== [], fn ($q) => $q->where(fn ($w) => $w->where($byNumber)->when($partner, fn ($p) => $p->orWhere('partner_id', $partner->id))))
            ->get();

        $candidates = [];
        foreach ($open as $invoice) {
            $openAmount = OpenAmount::of($invoice);
            if (Money::cmp($openAmount, '0') <= 0) {
                continue;
            }
            $reasons = [];
            $score = 0;
            $fullReference = in_array($invoice->normalized_number, $numbers, true);
            $partnerMatched = $partner !== null && $partner->id === $invoice->partner_id;
            // Skraćen broj („RN 1618“) vrijedi samo uz prepoznatog partnera i fakturu izdatu prije uplate.
            $shortReference = ! $fullReference && $partnerMatched && ! $namesOtherYear && in_array(self::sequence($invoice->normalized_number), $shortNumbers, true)
                && $invoice->issue_date !== null && $invoice->issue_date->lte($transaction->booked_on) && $invoice->issue_date->gte($transaction->booked_on->copy()->subYear());
            $orderReference = collect($orders)->contains(fn ($o) => str_contains((string) $invoice->order_reference, $o));
            $referenceMatched = $fullReference || $orderReference || $shortReference;
            if ($referenceMatched) {
                $reasons[] = match (true) {
                    $fullReference => 'broj fakture u opisu',
                    $orderReference => 'broj predračuna u opisu',
                    default => 'skraćen broj fakture u opisu',
                };
                $score += 50;
            }
            if ($partnerMatched) {
                $reasons[] = $partnerByWord ? 'partner po dijelu naziva' : 'partner po računu ili nazivu';
                $score += $partnerByWord ? 25 : 30;
            }
            if (! $referenceMatched && (! $partnerMatched || $namesOtherYear)) {
                continue;
            }
            $sameCurrency = $invoice->currency === $transaction->currency;
            if (! $sameCurrency) {
                $reasons[] = 'druga valuta ('.$invoice->currency.'): iznos potvrditi ručno';
            }
            $diff = Money::abs(Money::sub($openAmount, $remaining));
            $amountMatched = $sameCurrency && Money::cmp($diff, $tolerance) <= 0;
            // Bez broja fakture: faktura izdata poslije uplate dolazi u obzir samo kao avans u tačnom iznosu.
            if (! $referenceMatched && ! $amountMatched && $invoice->issue_date !== null && $invoice->issue_date->gt($transaction->booked_on)) {
                continue;
            }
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

        // Uplata veća od cijelog duga partnera, bez broja fakture (npr. kurir doznačava otkupnine), nije uplata tih faktura.
        if ($candidates !== [] && ! collect($candidates)->contains(fn (MatchCandidate $c) => $c->referenceMatched || ! $c->partial || $c->invoice->currency !== $transaction->currency)) {
            $total = collect($candidates)->reduce(fn ($sum, MatchCandidate $c) => Money::add($sum, OpenAmount::of($c->invoice)), '0');
            if (Money::cmp($remaining, Money::add($total, $tolerance)) > 0) {
                return collect();
            }
        }

        return collect($candidates)->sortByDesc(fn (MatchCandidate $c) => [$c->score, -$c->invoice->id])->values();
    }

    /**
     * Jedna uplata za više navedenih faktura: sve imaju broj i partnera, a zbir otvorenih iznosa je tačno jednak uplati.
     *
     * @param  Collection<int, MatchCandidate>  $candidates
     * @return Collection<int, MatchCandidate>
     */
    private function fullyCoveredGroup(Transaction $transaction, Collection $candidates): Collection
    {
        $sameCurrency = $candidates->filter(fn (MatchCandidate $c) => $c->partnerMatched && $c->invoice->currency === $transaction->currency);
        $glued = $this->gluedNumbers($transaction, $sameCurrency);
        $named = $glued->isNotEmpty() ? $glued : $sameCurrency->filter(fn (MatchCandidate $c) => $c->referenceMatched)->values();
        if ($named->count() < 2 || $named->pluck('invoice.partner_id')->unique()->count() !== 1) {
            return collect();
        }
        $sum = $named->reduce(fn ($s, MatchCandidate $c) => Money::add($s, OpenAmount::of($c->invoice)), '0');
        if (Money::cmp($sum, $this->remainingCapacity($transaction)) !== 0) {
            return collect();
        }

        return $named->map(fn (MatchCandidate $c) => new MatchCandidate($c->invoice, OpenAmount::of($c->invoice), $c->score, $c->reasons, true, true, true, false));
    }

    /**
     * Više brojeva spojenih u jedan niz: „263000000096118120“ su fakture 96, 118 i 120. Niz se dijeli na redne brojeve otvorenih
     * faktura partnera; vrijedi samo ako postoji tačno jedna podjela čiji je zbir jednak uplati.
     *
     * @param  Collection<int, MatchCandidate>  $candidates
     * @return Collection<int, MatchCandidate>
     */
    private function gluedNumbers(Transaction $transaction, Collection $candidates): Collection
    {
        $year = $transaction->booked_on->format('y');
        if (! preg_match('/(?<!\d)'.$year.'3000(\d{4,24})(?!\d)/', ($transaction->reference ?? '').' '.($transaction->description ?? ''), $m)) {
            return collect();
        }
        $bySequence = $candidates->filter(fn (MatchCandidate $c) => str_starts_with($c->invoice->normalized_number, $year.'/3000/'))
            ->keyBy(fn (MatchCandidate $c) => 'n'.self::sequence($c->invoice->normalized_number));
        $open = $bySequence->map(fn (MatchCandidate $c) => OpenAmount::of($c->invoice));
        $target = $this->remainingCapacity($transaction);
        $found = [];
        $split = function (string $rest, array $used) use (&$split, &$found, $open, $target): void {
            $rest = ltrim($rest, '0');
            if ($rest === '') {
                $sum = array_reduce($used, fn ($s, $k) => Money::add($s, $open[$k]), '0');
                if ($used !== [] && Money::cmp($sum, $target) === 0) {
                    sort($used);
                    $found[implode(',', $used)] = $used;
                }

                return;
            }
            foreach ($open->keys() as $key) {
                $number = substr($key, 1);
                if ($number !== '' && ! in_array($key, $used, true) && str_starts_with($rest, $number)) {
                    $split(substr($rest, strlen($number)), [...$used, $key]);
                }
            }
        };
        $split($m[1], []);

        return count($found) === 1 ? collect(reset($found))->map(fn ($k) => $bySequence[$k])->values() : collect();
    }

    /** Ručno ili automatsko knjiženje: raspodjela + status transakcije. */
    public function apply(Transaction $transaction, Invoice $invoice, string $amount, User $by, ?string $note = null): Allocation
    {
        $allocation = Money::cmp($transaction->amount, '0') > 0 || $invoice->direction === 'payable'
            ? $this->allocations->allocatePayment($invoice, $transaction, $amount, $by, $note)
            : $this->allocations->refund($invoice, $transaction, $amount, $by, $note);
        $this->knownAccounts = null;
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

    /** Partner po IBAN-u (potvrđen ili nepotvrđen račun), po računu iz ranijih uparivanja, zatim po normalizovanom nazivu. */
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
        if ($iban !== null && ($known = $this->partnerFromHistory($transaction->organization_id, $iban))) {
            return $known;
        }
        $name = $transaction->counterparty_name ? PartnerService::normalizeName($transaction->counterparty_name) : '';
        if ($name === '') {
            return null;
        }
        $orgId = $transaction->organization_id;
        if (! array_key_exists($name, $this->partnerByName[$orgId] ?? [])) {
            $this->partnerByName[$orgId][$name] = $this->partnerByName($orgId, $name);
        }

        return $this->partnerByName[$orgId][$name];
    }

    private function partnerByName(int $orgId, string $name): ?Partner
    {
        $index = collect($this->partnerIndex($orgId));
        $exact = $index->first(fn ($p) => $p['name'] === $name);
        if ($exact) {
            return $exact['partner'];
        }
        // Prefiks bez pravnog oblika: „apoteka zdravlje d o o tuzla“ ~ „apoteka zdravlje“
        $needle = self::stripLegalForm($name);
        if ($needle === '') {
            return null;
        }
        $byPrefix = $index->filter(fn ($p) => $p['stripped'] !== '' && (str_starts_with($needle, $p['stripped']) || str_starts_with($p['stripped'], $needle)));

        return $byPrefix->count() === 1 ? $byPrefix->first()['partner'] : null;
    }

    /** @return list<array{partner: Partner, name: string, stripped: string}> */
    private function partnerIndex(int $orgId): array
    {
        return $this->partnerIndex[$orgId] ??= Partner::query()->where('organization_id', $orgId)->orderBy('id')->get(['id', 'name', 'normalized_name'])
            ->map(function (Partner $p) {
                $name = PartnerService::normalizeName($p->normalized_name ?: $p->name);

                return ['partner' => $p, 'name' => $name, 'stripped' => self::stripLegalForm($name)];
            })->all();
    }

    private static function stripLegalForm(string $name): string
    {
        return trim(preg_replace('/\b(d ?o ?o|a ?d|s ?p|obrt|gmbh|ltd|llc|demo kupac|demo dobavljac|demo kurir)\b/', ' ', $name) ?? $name);
    }

    /** Račun s kojeg je ranije uparena uplata isključivo jednog partnera. */
    private function partnerFromHistory(int $orgId, string $account): ?Partner
    {
        if ($this->knownAccounts === null) {
            $this->knownAccounts = [];
            $rows = Allocation::query()->join('transactions', 'transactions.id', '=', 'allocations.transaction_id')->join('invoices', 'invoices.id', '=', 'allocations.invoice_id')
                ->where('allocations.type', Allocation::TYPE_PAYMENT)->whereNotNull('transactions.counterparty_account')
                ->whereNull('allocations.reverses_allocation_id')
                ->whereNotIn('allocations.id', Allocation::query()->whereNotNull('reverses_allocation_id')->select('reverses_allocation_id'))
                ->distinct()->toBase()->get(['transactions.organization_id', 'transactions.counterparty_account', 'invoices.partner_id']);
            foreach ($rows as $row) {
                $key = PartnerBankAccount::normalizeIban($row->counterparty_account) ?? '';
                $seen = array_key_exists($key, $this->knownAccounts[$row->organization_id] ?? []);
                $same = $seen && $this->knownAccounts[$row->organization_id][$key] === (int) $row->partner_id;
                $this->knownAccounts[$row->organization_id][$key] = ! $seen || $same ? (int) $row->partner_id : null;
            }
        }
        $id = $this->knownAccounts[$orgId][$account] ?? null;

        return $id ? Partner::query()->where('organization_id', $orgId)->find($id) : null;
    }

    /** Nazivi dijele riječ koju nema više od tri partnera („safet“, ne „apoteka“). Koristi se samo uz pun broj fakture. */
    private function sharesRareWord(Transaction $transaction, Partner $partner): bool
    {
        $orgId = $transaction->organization_id;
        if (! isset($this->wordCounts[$orgId])) {
            $this->wordCounts[$orgId] = array_count_values(collect($this->partnerIndex($orgId))->flatMap(fn ($p) => array_unique(explode(' ', $p['name'])))->all());
        }
        $payer = explode(' ', PartnerService::normalizeName((string) $transaction->counterparty_name));
        foreach (array_intersect($payer, explode(' ', PartnerService::normalizeName($partner->normalized_name ?: $partner->name))) as $word) {
            if (strlen($word) >= 4 && ! ctype_digit($word) && ($this->wordCounts[$orgId][$word] ?? 0) <= 3) {
                return true;
            }
        }

        return false;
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

        // Broj pisan spojeno ili uz slova: „263000001511“, „RN26-3000-001379“, „predračun26 3000 000562“
        if (preg_match_all('/(?<!\d)(\d{2})[\s\/\-.]*(\d{4})[\s\/\-.]*(\d{6})(?!\d)/u', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $found[InvoiceNumber::normalize($x[1].'-'.$x[2].'-'.$x[3])] = true;
            }
        }

        return array_map('strval', array_keys($found));
    }

    /**
     * Puni brojevi u zapisu kakav PANTHEON koristi za predračune („26-0101-000562“); fakture se prepoznaju po svom broju.
     *
     * @param  list<string>  $numbers
     * @return list<string>
     */
    private function orderNumbers(array $numbers): array
    {
        $orders = [];
        foreach ($numbers as $number) {
            if (preg_match('/^(\d{2})\/(\d{3,4})\/(\d{1,6})$/', $number, $m) && $m[2] !== '3000') {
                $orders[] = sprintf('%s-%04d-%06d', $m[1], $m[2], $m[3]);
            }
        }

        return $orders;
    }

    /**
     * Samostalni brojevi od 3 do 6 cifara („RN BR001618“, „1208,1209“), bez vodećih nula.
     *
     * @return list<string>
     */
    private function shortNumbersIn(Transaction $transaction): array
    {
        preg_match_all('/(?<!\d)\d{3,6}(?!\d)/', ($transaction->reference ?? '').' '.($transaction->description ?? ''), $m);

        return array_values(array_unique(array_filter(array_map(fn ($n) => ltrim($n, '0'), $m[0]), fn ($n) => strlen($n) >= 2)));
    }

    /** Redni broj iz broja oblika godina/vrsta/broj („26/3000/1618“ → „1618“); za druge oblike null. */
    private static function sequence(string $normalized): ?string
    {
        return preg_match('/^\d{2}\/\d{4}\/(\d+)$/', $normalized, $m) ? $m[1] : null;
    }

    /**
     * Opis navodi pune brojeve faktura, ali samo iz ranijih godina: uplata nije za ovogodišnje fakture.
     *
     * @param  list<string>  $numbers
     */
    private function namesOnlyEarlierYears(array $numbers, int $year): bool
    {
        $years = [];
        foreach ($numbers as $number) {
            if (preg_match('/^(\d{2})\/3000\/\d{1,6}$/', $number, $m)) {
                $years[] = (int) $m[1];
            }
        }

        return $years !== [] && max($years) < $year;
    }
}
