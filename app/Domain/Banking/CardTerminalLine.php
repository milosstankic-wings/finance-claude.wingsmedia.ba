<?php

namespace App\Domain\Banking;

use App\Domain\Money\Money;

/** Opis kartične stavke na NLB izvodu: terminal, iznos prodaje i dan prodaje. Broj kartice se ne čita. */
final class CardTerminalLine
{
    private function __construct(public readonly string $terminal, public readonly ?string $gross, public readonly ?string $soldOn) {}

    public static function parse(string $description): ?self
    {
        if (! preg_match('/\bTerm ID\s+([A-Z0-9]+)/i', $description, $terminal)) {
            return null;
        }
        $gross = preg_match('/AUTH\.CODE\s+\S+\s+([\d,]+\.\d{2})\s+BAM\b/i', $description, $m) ? str_replace(',', '', $m[1]) : null;
        $soldOn = preg_match('/\bVREME\s*(\d{4})(\d{2})(\d{2})\d{6}/', $description, $d) && checkdate((int) $d[2], (int) $d[3], (int) $d[1]) ? "$d[1]-$d[2]-$d[3]" : null;

        return new self(strtoupper($terminal[1]), $gross, $soldOn);
    }

    /** Pun iznos s terminala: prodaja, ili odliv kad je povrat kupcu odnosno kupovina karticom firme. Provizija je samo dio iznosa. */
    public function isFullAmount(string $amount): bool
    {
        return $this->gross !== null && Money::cmp(Money::abs($amount), $this->gross) === 0;
    }
}
