<?php

namespace App\Domain\Banking;

use App\Domain\Money\Money;
use App\Models\BankAccount;
use App\Models\Transaction;
use App\Models\TransferLink;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Uparivanje vlastitih transfera na obje strane i konverzija valuta (codex 4.2).
 * Interni prenos: isti iznos, suprotan smjer, dva različita računa organizacije u istoj valuti, datum ±N dana.
 * Konverzija: odliv u jednoj valuti i priliv u drugoj na računima organizacije u ±N dana, opis o konverziji ili
 * iznos u skladu s fiksnim kursom (EUR); naknada je zasebna transakcija (kind=fee) istog dana na računu odliva.
 * Konverzija i plaćanje iz deviza su JEDAN eksterni odliv (samo devizno plaćanje je eksterno; konverzija je interna).
 */
class TransferMatcher
{
    public function __construct(private readonly OwnMovement $ownMovement = new OwnMovement()) {}

    /** @return array{internal_transfers:int, fx_conversions:int} */
    public function match(int $organizationId, ?string $from = null, ?string $to = null): array
    {
        $query = Transaction::query()
            ->where('organization_id', $organizationId)
            ->whereNull('transfer_link_id')
            ->whereIn('kind', ['external', 'internal_transfer', 'fx_conversion', 'unclassified', 'fee'])
            ->where(fn ($q) => $q->whereNull('classified_by')->orWhere('classified_by', '!=', 'user'))
            ->orderBy('booked_on');
        if ($from) {
            $query->whereDate('booked_on', '>=', $from);
        }
        if ($to) {
            $query->whereDate('booked_on', '<=', $to);
        }
        $all = $query->get();
        $days = (int) config('banking.transfer_match_days', 2);
        $counts = ['internal_transfers' => 0, 'fx_conversions' => 0];

        $movable = $all->filter(fn (Transaction $t) => $t->kind !== 'fee');
        $outs = $movable->filter(fn (Transaction $t) => Money::cmp($t->amount, '0') < 0);
        $ins = $movable->filter(fn (Transaction $t) => Money::cmp($t->amount, '0') > 0);
        $used = [];
        // traži se samo po okolnim danima: poređenje svakog odliva sa svakim prilivom traje minutama kad ima hiljade stavki
        $insByDay = $ins->groupBy(fn (Transaction $t) => $t->booked_on->toDateString());
        $byAccountDay = $all->groupBy(fn (Transaction $t) => $t->bank_account_id.'|'.$t->booked_on->toDateString());

        // 0) kupovina deviza za plaćanje u inostranstvo: obje strane nose istu referencu banke
        $byReference = $ins->filter(fn (Transaction $t) => self::coverReference($t) !== null)->groupBy(fn (Transaction $t) => self::coverReference($t));
        foreach ($outs as $out) {
            $reference = self::coverReference($out);
            $in = $reference === null ? null : $byReference->get($reference)?->first(fn (Transaction $in) => ! isset($used[$in->id]) && $in->currency !== $out->currency);
            if ($in) {
                $this->link('fx_conversion', $out, $in, null, $this->conversionRate($out, $in));
                $this->fillBam($out, $in, $reference);
                $used[$out->id] = $used[$in->id] = true;
                $counts['fx_conversions']++;
            }
        }

        foreach ($outs as $out) {
            if (isset($used[$out->id])) {
                continue;
            }
            $near = collect(range(-$days, $days))->flatMap(fn (int $d) => $insByDay->get($out->booked_on->copy()->addDays($d)->toDateString(), []));
            // 1) interni prenos u istoj valuti
            $candidate = $near->first(function (Transaction $in) use ($out, $used) {
                return ! isset($used[$in->id])
                    && $in->bank_account_id !== $out->bank_account_id
                    && $in->currency === $out->currency
                    && Money::cmp($in->amount, Money::abs($out->amount)) === 0
                    && $this->ownMovement->possible($out) && $this->ownMovement->possible($in);
            });
            if ($candidate) {
                $this->link('internal_transfer', $out, $candidate, null, null);
                $used[$out->id] = $used[$candidate->id] = true;
                $counts['internal_transfers']++;

                continue;
            }
            // 2) konverzija u drugu valutu
            $candidate = $near->first(function (Transaction $in) use ($out, $used) {
                return ! isset($used[$in->id])
                    && $in->bank_account_id !== $out->bank_account_id
                    && $in->currency !== $out->currency
                    && $this->looksLikeConversion($out, $in);
            });
            if ($candidate) {
                $fee = $this->findFee($out, $byAccountDay->get($out->bank_account_id.'|'.$out->booked_on->toDateString(), collect()), $used);
                $this->link('fx_conversion', $out, $candidate, $fee, $this->conversionRate($out, $candidate));
                $used[$out->id] = $used[$candidate->id] = true;
                if ($fee) {
                    $used[$fee->id] = true;
                }
                $counts['fx_conversions']++;
            }
        }

        return $counts;
    }

    private function looksLikeConversion(Transaction $out, Transaction $in): bool
    {
        $desc = Str::ascii(mb_strtolower((string) $out->description.' '.(string) $in->description));
        $named = Str::contains($desc, config('banking.classification_keywords.fx_conversion', []));
        if (! $named && (! $this->ownMovement->possible($out) || ! $this->ownMovement->possible($in))) {
            return false; // isti iznos kod kupca i dobavljača je slučajnost, ne konverzija
        }
        // iznosi moraju odgovarati i kad opis kaže „konverzija“, inače se veže pogrešan par istog dana; banka na USD uzima veću razliku
        $tolerance = (string) ($named ? config('banking.fx_conversion_named_tolerance_pct', '5') : config('banking.fx_conversion_tolerance_pct', '1.5'));
        $outBam = $out->currency === 'BAM' ? Money::abs($out->amount) : $out->amount_bam;
        $inBam = $in->currency === 'BAM' ? $in->amount : $in->amount_bam;
        if ($outBam === null || $inBam === null || Money::isZero($inBam)) {
            return $named;
        }
        $diffPct = Money::mul(Money::div(Money::abs(Money::sub(Money::abs($outBam), Money::abs($inBam))), Money::abs($inBam), 8), '100');

        return Money::cmp($diffPct, $tolerance) <= 0;
    }

    private static function coverReference(Transaction $t): ?string
    {
        return preg_match('/pokri[cć]e po ino pla[cć]anju za referencu\s+(\d{9,})/iu', (string) $t->description, $m) ? $m[1] : null;
    }

    /** Devizni izvod ASA banke nema protivvrijednost: plaćeni KM iznos konverzije je stvarna vrijednost i za plaćanje s iste reference. */
    private function fillBam(Transaction $out, Transaction $in, string $reference): void
    {
        if ($out->currency !== 'BAM' || Money::isZero($in->amount)) {
            return;
        }
        $rate = Money::div(Money::abs($out->amount), $in->amount, 8);
        $same = Transaction::where('bank_account_id', $in->bank_account_id)->whereNull('amount_bam')->where('description', 'like', '%'.$reference.'%')->get();
        foreach ($same as $t) {
            $t->update(['amount_bam' => FxConverter::convert($t->amount, $rate), 'fx_rate' => $rate]);
        }
    }

    private function findFee(Transaction $out, Collection $sameDay, array $used): ?Transaction
    {
        return $sameDay->first(function (Transaction $t) use ($out, $used) {
            return ! isset($used[$t->id])
                && $t->id !== $out->id
                && Money::cmp($t->amount, '0') < 0
                && ($t->kind === 'fee' || preg_match('/naknad|provizij/iu', (string) $t->description) === 1);
        });
    }

    private function conversionRate(Transaction $out, Transaction $in): ?string
    {
        $fxSide = $out->currency === 'BAM' ? $in : $out;
        $bamSide = $out->currency === 'BAM' ? $out : $in;
        if ($bamSide->currency !== 'BAM' || Money::isZero($fxSide->amount)) {
            return null;
        }

        return Money::div(Money::abs($bamSide->amount), Money::abs($fxSide->amount), 8);
    }

    private function link(string $type, Transaction $out, Transaction $in, ?Transaction $fee, ?string $rate): TransferLink
    {
        return DB::transaction(function () use ($type, $out, $in, $fee, $rate) {
            $cost = null;
            if ($type === 'fx_conversion' && $rate !== null) {
                $fxSide = $out->currency === 'BAM' ? $in : $out;
                $official = config('banking.fixed_rates_to_bam.'.$fxSide->currency);
                if ($official !== null) {
                    $bamSide = $out->currency === 'BAM' ? $out : $in;
                    $cost = Money::sub(Money::abs($bamSide->amount), FxConverter::convert(Money::abs($fxSide->amount), $official));
                    if ($out->currency !== 'BAM') {
                        $cost = Money::neg($cost);
                    }
                }
            }
            $link = TransferLink::create([
                'type' => $type,
                'out_transaction_id' => $out->id,
                'in_transaction_id' => $in->id,
                'fee_transaction_id' => $fee?->id,
                'fx_rate' => $rate,
                'conversion_cost_bam' => $cost,
                'linked_by' => 'rule',
            ]);
            foreach ([$out, $in] as $tx) {
                $tx->transfer_link_id = $link->id;
                $tx->kind = $type;
                $tx->flow_class = 'internal';
                $tx->classified_by = 'rule';
                $tx->match_status = 'matched';
                $tx->save();
            }
            if ($fee) {
                $fee->kind = 'fee';
                $fee->flow_class = 'operating';
                $fee->classified_by = 'rule';
                $fee->save();
            }

            return $link;
        });
    }

    /** Ručno uparivanje koje je korisnik potvrdio. */
    public function linkManually(Transaction $out, Transaction $in, string $type, ?Transaction $fee = null): TransferLink
    {
        $link = $this->link($type, $out, $in, $fee, $type === 'fx_conversion' ? $this->conversionRate($out, $in) : null);
        $link->linked_by = 'user';
        $link->save();

        return $link;
    }

    /** Računi organizacije (za provjeru da su obje strane „naše“). */
    public static function accountIds(int $organizationId): array
    {
        return BankAccount::where('organization_id', $organizationId)->pluck('id')->all();
    }
}
