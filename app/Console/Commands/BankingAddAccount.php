<?php

namespace App\Console\Commands;

use App\Domain\Money\Money;
use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\Organization;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class BankingAddAccount extends Command
{
    protected $signature = 'banking:add-account';

    protected $description = 'Dodaj bankovni račun firme i stanje od kojeg aplikacija počinje računati';

    public function handle(): int
    {
        $org = Organization::where('is_default', true)->first();
        if (! $org) {
            $this->error('Prvo pokreni: php artisan app:setup');

            return self::FAILURE;
        }
        Bank::ensureDefaults();
        $bank = Bank::where('code', $this->choice('Banka', Bank::orderBy('code')->pluck('code')->all()))->firstOrFail();
        $currency = $this->choice('Valuta', ['BAM', 'EUR', 'USD'], 'BAM');
        $name = trim((string) $this->ask('Naziv računa', strtoupper($bank->code).' '.($currency === 'BAM' ? 'KM' : $currency)));
        $number = preg_replace('/\s/', '', (string) $this->ask('Broj računa'));
        $iban = strtoupper(preg_replace('/\s/', '', (string) $this->ask('IBAN (prazno ako ga ne znaš)', '')));
        $overdraft = Money::parse((string) $this->ask('Dozvoljeni minus (0 ako ga nema)', '0'));
        $balanceText = trim((string) $this->ask('Stanje na kraju dana presjeka (prazno ako je nepoznato)', ''));
        $balance = $balanceText === '' ? null : Money::parse($balanceText);
        $dateText = $balanceText === '' ? null : trim((string) $this->ask('Datum presjeka (dd.mm.gggg)'));
        $date = $dateText !== null && Carbon::hasFormat($dateText, 'd.m.Y') ? Carbon::createFromFormat('d.m.Y', $dateText)->toDateString() : null;

        if ($name === '' || $number === '' || $overdraft === null || ($balanceText !== '' && ($balance === null || $date === null))) {
            $this->error('Broj računa, iznosi ili datum nisu ispravni. Ništa nije upisano.');

            return self::FAILURE;
        }
        if (BankAccount::where('bank_id', $bank->id)->where('account_number', $number)->where('currency', $currency)->exists()) {
            $this->error('Ovaj račun već postoji.');

            return self::FAILURE;
        }
        BankAccount::create(['organization_id' => $org->id, 'bank_id' => $bank->id, 'name' => $name, 'account_number' => $number, 'iban' => $iban ?: null, 'currency' => $currency,
            'type' => $currency === 'BAM' ? 'current' : 'fx', 'overdraft_limit' => $overdraft, 'opening_balance' => $balance, 'opening_balance_date' => $date]);
        $this->info("Račun „{$name}“ je dodat.".($balance === null ? ' Stanje je nepoznato dok ne stigne prvi izvod.' : ''));

        return self::SUCCESS;
    }
}
