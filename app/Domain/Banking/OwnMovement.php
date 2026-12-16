<?php

namespace App\Domain\Banking;

use App\Models\BankAccount;
use App\Models\Organization;
use App\Models\Transaction;
use Illuminate\Support\Str;

/** Da li transakcija može biti kretanje između vlastitih računa, sudeći po drugoj strani. */
final class OwnMovement
{
    /** @var array<int, array{name:string, accounts:list<string>}> */
    private array $own = [];

    /** Druga strana je nepoznata ili smo to mi. Tuđi naziv znači da prenos nije vlastiti, ma šta pisalo u svrsi. */
    public function possible(Transaction $tx): bool
    {
        $name = self::plain((string) $tx->counterparty_name);
        if ($name === '') {
            return true;
        }
        $own = $this->own[$tx->organization_id] ??= [
            // prve dvije riječi naziva firme („wings media“), bez oblika i sjedišta
            'name' => implode(' ', array_slice(explode(' ', self::plain((string) Organization::find($tx->organization_id)?->name)), 0, 2)),
            'accounts' => BankAccount::where('organization_id', $tx->organization_id)->pluck('account_number')->map(self::digits(...))->filter()->values()->all(),
        ];
        $account = self::digits((string) $tx->counterparty_account);

        return ($own['name'] !== '' && str_contains($name, $own['name'])) || ($account !== '' && in_array($account, $own['accounts'], true));
    }

    public static function digits(string $value): string
    {
        return preg_replace('/\D/', '', $value);
    }

    private static function plain(string $value): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($value))));
    }
}
