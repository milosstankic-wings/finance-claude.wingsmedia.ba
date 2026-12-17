<?php

namespace App\Domain\Treasury;

use App\Domain\Money\Money;
use App\Models\Organization;
use App\Models\Transaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Prijedlozi fiksnih troškova iz plaćanja na izvodima. Samo prijedlog: u plan ulazi tek kad ga korisnik potvrdi.
 *
 * Trošak se predlaže kad se ista druga strana plaća najmanje u tri mjeseca od posljednja četiri završena i tekućeg, najviše dva puta
 * mjesečno, i kad je iznos sličan ili opis govori da je račun redovan (najam, struja, telefon, kamata…).
 * Plate, porezi, isplate vlasniku i kretanja između vlastitih računa se ne predlažu: imaju svoja mjesta u aplikaciji.
 */
class RecurringSuggestions
{
    private const MONTHS = 4;

    private const MIN_MONTHS = 3;

    /** Najveća razlika između najmanjeg i najvećeg mjesečnog iznosa, u procentima srednjeg, da bi iznos bio „isti“. */
    private const STEADY_PCT = '20';

    private const KIND_WORDS = [
        'loan_principal' => ['lizing', 'leasing', 'anuitet', 'rata kredita', 'kamat'],
        'rent' => ['zakup', 'kirij', 'najam', 'najamnin'],
        'utilities' => ['komunaln', 'elektr', 'struj', 'vodovod', 'grijanj', 'toplan', 'plin'],
        'telecom' => ['telemach', 'telekom', 'm tel', 'mtel', 'bh telecom', 'ht eronet', 'internet', 'telefon'],
        'insurance' => ['osiguranj'],
        'marketing' => ['facebk', 'facebook', 'google ads', 'meta ads', 'tiktok'],
        'subscription' => ['google', 'microsoft', 'adobe', 'mailerlite', 'hosting', 'shopify', 'openai', 'anthropic', 'claude', 'canva', 'licenc', 'odrzavanje softver'],
        'services' => ['knjigovod', 'racunovod', 'advokat', 'zastitu na radu', 'ciscenj', 'pretplat'],
    ];

    /** @return Collection<int, array{key:string,name:string,kind:string,amount:string,currency:string,is_estimate:bool,first_due_on:string,months:list<array{month:string,amount:string}>}> */
    public function list(Organization $organization, Carbon $today): Collection
    {
        $from = $today->copy()->startOfMonth()->subMonths(self::MONTHS);
        $decided = DB::table('recurring_suggestion_decisions')->where('organization_id', $organization->id)->pluck('suggestion_key')->all();

        return Transaction::query()->where('organization_id', $organization->id)->where('source_type', 'statement')->where('amount', '<', 0)
            ->whereIn('kind', ['external', 'interest'])->whereDate('booked_on', '>=', $from->toDateString())->whereDate('booked_on', '<=', $today->toDateString())
            ->orderBy('booked_on')->get()
            ->reject(fn (Transaction $t) => $this->isTax($t))
            ->groupBy(fn (Transaction $t) => $this->key($t))
            ->forget('')->reject(fn ($group, $key) => in_array($key, $decided, true))
            ->map(fn (Collection $group, string $key) => $this->suggestion($key, $group, $today))
            ->filter()->sort(fn ($a, $b) => Money::cmp($b['amount'], $a['amount']))->values();
    }

    public function decide(Organization $organization, string $key, string $decision, ?int $userId): void
    {
        DB::table('recurring_suggestion_decisions')->updateOrInsert(
            ['organization_id' => $organization->id, 'suggestion_key' => $key],
            ['decision' => $decision, 'decided_by' => $userId, 'created_at' => now(), 'updated_at' => now()],
        );
    }

    /** @param Collection<int, Transaction> $group */
    private function suggestion(string $key, Collection $group, Carbon $today): ?array
    {
        $thisMonth = $today->format('Y-m');
        $byMonth = $group->groupBy(fn (Transaction $t) => $t->booked_on->format('Y-m'));
        $full = $byMonth->reject(fn ($g, $month) => $month === $thisMonth);
        $lastMonth = $today->copy()->startOfMonth()->subMonth()->format('Y-m');
        if ($full->count() < 2 || $byMonth->count() < self::MIN_MONTHS || (! $full->has($lastMonth) && ! $byMonth->has($thisMonth)) || $full->max(fn ($g) => $g->count()) > 2) {
            return null;
        }
        $totals = $full->map(fn ($g) => Money::abs(Money::add(...$g->pluck('amount')->all())));
        $sorted = $totals->values()->sort(fn ($a, $b) => Money::cmp($a, $b))->values();
        $middle = $sorted[intdiv($sorted->count(), 2)];
        $spread = Money::mul(Money::div(Money::sub($sorted->last(), $sorted->first()), $middle, 8), '100');
        $kind = $this->kind($group);
        $steady = Money::cmp($spread, self::STEADY_PCT) <= 0;
        if (! $steady && $kind === null) {
            return null; // dobavljač robe, ne fiksni trošak
        }
        $last = $group->last();
        $day = (int) $full->flatten()->map(fn (Transaction $t) => $t->booked_on->day)->sort()->values()->median();
        $due = $today->copy()->startOfMonth();
        if ($byMonth->has($thisMonth)) {
            $due->addMonthNoOverflow();
        }
        $same = Money::cmp($sorted->first(), $sorted->last()) === 0;

        return [
            'key' => $key, 'name' => Str::limit(trim((string) ($last->counterparty_name ?: $last->description)), 100, ''),
            'purpose' => $last->counterparty_name ? Str::limit((string) $last->description, 70) : null,
            'kind' => $kind ?? 'other', 'amount' => $same ? $sorted->last() : $middle, 'currency' => $last->currency, 'is_estimate' => ! $same,
            'first_due_on' => $due->day(min($day, $due->daysInMonth))->toDateString(),
            'months' => $totals->map(fn ($amount, $month) => ['month' => $month, 'amount' => $amount])->values()->all(),
        ];
    }

    /** Ista druga strana: broj računa je pouzdaniji od naziva, koji se na izvodima piše na više načina. */
    private function key(Transaction $t): string
    {
        $name = self::plain((string) $t->counterparty_name);
        $account = preg_replace('/\D/', '', (string) $t->counterparty_account);
        $description = self::plain((string) $t->description);
        if ($name === '' || $t->kind === 'interest') {
            // banka bez naziva: kreditna partija razlikuje jednu kamatu od druge
            $id = preg_match('/\b\d{8,16}\b/', $description, $m) ? $m[0] : preg_replace('/\d+/', '', $description);
            $id = $id === '' ? '' : 'opis:'.$id;
        } elseif (trim($account, '0') !== '' && ! preg_match('/0{9,}$/', $account)) {
            $id = 'racun:'.$account;
        } else {
            $words = array_values(array_filter(explode(' ', $name), fn ($w) => strlen($w) > 2 && ! preg_match('/\d/', $w) && ! in_array($w, ['doo', 'the', 'www', 'com', 'http', 'https', 'crd', 'trx', 'terminal'], true)));
            $id = $words === [] ? '' : 'naziv:'.implode(' ', array_slice($words, 0, 2));
        }

        return $id === '' ? '' : hash('sha256', $id.'|'.$t->currency);
    }

    /** @param Collection<int, Transaction> $group */
    private function kind(Collection $group): ?string
    {
        $text = self::plain($group->map(fn (Transaction $t) => $t->counterparty_name.' '.$t->description)->implode(' '));
        foreach (self::KIND_WORDS as $kind => $words) {
            if (Str::contains($text, $words)) {
                return $kind;
            }
        }

        return null;
    }

    private function isTax(Transaction $t): bool
    {
        return preg_match('/\b(uio|javni[h]? prihod\w*|porez\w*|indirekt\w*|carin\w*|budzet|depoz racun|akontacij\w*)\b/', self::plain($t->counterparty_name.' '.$t->description)) === 1;
    }

    private static function plain(string $value): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($value))));
    }
}
