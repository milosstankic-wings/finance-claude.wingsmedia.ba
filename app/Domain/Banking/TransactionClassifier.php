<?php

namespace App\Domain\Banking;

use App\Domain\Money\Money;
use App\Models\Transaction;
use Illuminate\Support\Str;

/**
 * Klasifikacija transakcije po opisu (pravila iz config/banking.php). Korisnik može ručno promijeniti vrstu
 * (classified_by = user) i tada je pravila više ne diraju.
 *
 * kind: external, payroll, payroll_contrib, internal_transfer, fx_conversion, fx_revaluation, fee, interest, loan_drawdown, loan_principal, owner, cash, unclassified
 * flow_class: operating, investing, financing, owner, internal, noncash, unclassified
 */
class TransactionClassifier
{
    public const KIND_FLOW = [
        'external' => 'operating',
        'internal_transfer' => 'internal',
        'fx_conversion' => 'internal',
        'fx_revaluation' => 'noncash',
        'fee' => 'operating',
        'payroll' => 'operating',
        'payroll_contrib' => 'operating',
        'interest' => 'operating',
        'loan_drawdown' => 'financing',
        'loan_principal' => 'financing',
        'owner' => 'owner',
        'cash' => 'operating',
        'unclassified' => 'unclassified',
    ];

    public function __construct(private readonly OwnMovement $ownMovement = new OwnMovement()) {}

    /** @return array{kind: string, flow_class: string} */
    public function classify(Transaction $tx): array
    {
        $desc = Str::ascii(mb_strtolower((string) $tx->description.' '.(string) $tx->counterparty_name));
        $keywords = config('banking.classification_keywords', []);

        if (Money::isZero($tx->amount) && $this->matches($desc, $keywords['fx_revaluation'] ?? [])) {
            return ['kind' => 'fx_revaluation', 'flow_class' => 'noncash'];
        }
        if (Money::cmp($tx->amount, '0') < 0 && ! $this->matches($desc, $keywords['payroll_exclude'] ?? [])) {
            foreach (['payroll_contrib', 'payroll'] as $kind) {
                $pattern = config('banking.payroll_patterns.'.$kind);
                if ($pattern && preg_match($pattern, $desc)) {
                    return ['kind' => $kind, 'flow_class' => self::KIND_FLOW[$kind]];
                }
            }
        }
        // odliv u punom iznosu s opisa je povrat kupcu ili kupovina karticom firme, nije provizija
        if (Money::cmp($tx->amount, '0') < 0 && CardTerminalLine::parse((string) $tx->description)?->isFullAmount((string) $tx->amount)) {
            return ['kind' => 'external', 'flow_class' => 'operating'];
        }
        // provizija banke po kartičnoj uplati: odliv s istom oznakom terminala kao i uplata
        if (Money::cmp($tx->amount, '0') < 0 && str_contains($desc, 'term id')) {
            return ['kind' => 'fee', 'flow_class' => self::KIND_FLOW['fee']];
        }
        // uplata vlastitoj banci gdje je svrha samo broj kreditne partije
        if (Money::cmp($tx->amount, '0') < 0 && preg_match('/\bbank/', Str::ascii(mb_strtolower((string) $tx->counterparty_name))) && preg_match('/^\d{16}$/', trim((string) $tx->description))) {
            return ['kind' => 'loan_principal', 'flow_class' => self::KIND_FLOW['loan_principal']];
        }
        foreach (['loan_principal', 'loan_drawdown', 'interest', 'fee', 'owner', 'fx_conversion', 'internal_transfer'] as $kind) {
            if ($this->matches($desc, $keywords[$kind] ?? [])) {
                if ($kind === 'loan_drawdown' && Money::cmp($tx->amount, '0') < 0) {
                    continue; // povlačenje kredita je priliv; odliv s tom riječi nije povlačenje
                }
                if ($kind === 'internal_transfer' && ! $this->ownMovement->possible($tx)) {
                    continue; // „prenos sredstava“ od kurira ili kupca je uplata, ne vlastiti prenos
                }
                if ($kind === 'loan_principal' && Money::cmp($tx->amount, '0') > 0) {
                    continue; // otplata je odliv
                }

                return ['kind' => $kind, 'flow_class' => self::KIND_FLOW[$kind]];
            }
        }

        return ['kind' => 'external', 'flow_class' => 'operating'];
    }

    public function apply(Transaction $tx): Transaction
    {
        if ($tx->classified_by === 'user') {
            return $tx;
        }
        $c = $this->classify($tx);
        $tx->kind = $c['kind'];
        $tx->flow_class = $c['flow_class'];
        $tx->classified_by = 'rule';

        return $tx;
    }

    /** @param list<string> $needles */
    private function matches(string $haystack, array $needles): bool
    {
        foreach ($needles as $n) {
            if ($n !== '' && str_contains($haystack, $n)) {
                return true;
            }
        }

        return false;
    }
}
