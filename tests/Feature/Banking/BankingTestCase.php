<?php

namespace Tests\Feature\Banking;

use App\Domain\Banking\Dto\StatementDraft;
use App\Domain\Banking\Dto\StatementLineDraft;
use App\Domain\Banking\StatementImportService;
use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\Organization;
use App\Models\Statement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

abstract class BankingTestCase extends TestCase
{
    use RefreshDatabase;

    protected Organization $org;

    protected Bank $nlb;

    protected Bank $asa;

    protected string $fakeRoot;

    protected function tearDown(): void
    {
        if (isset($this->fakeRoot) && is_dir($this->fakeRoot)) {
            (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($this->fakeRoot);
        }
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Zaseban korijen po procesu: paralelni test-procesi drugih modula brišu zajednički lažni disk.
        $this->fakeRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'wf-banking-'.getmypid().'-'.bin2hex(random_bytes(4));
        Storage::fake(config('documents.disk') ?? 'local', ['root' => $this->fakeRoot]);
        $this->org = Organization::create(['name' => 'Test org', 'is_default' => true]);
        $this->nlb = Bank::create(['code' => 'nlb', 'name' => 'NLB Banka a.d.']);
        $this->asa = Bank::create(['code' => 'asa', 'name' => 'ASA Banka d.d.']);
    }

    protected function account(string $name, string $currency = 'BAM', ?string $opening = null, string $number = null, Bank $bank = null, string $limit = '0'): BankAccount
    {
        $number ??= (string) random_int(10000000, 99999999);

        return BankAccount::create([
            'organization_id' => $this->org->id,
            'bank_id' => ($bank ?? $this->nlb)->id,
            'name' => $name,
            'account_number' => $number,
            'iban' => 'BA39 5620 '.substr(str_pad($number, 12, '0', STR_PAD_LEFT), 0, 4).' 0000 0000',
            'currency' => $currency,
            'type' => $currency === 'BAM' ? 'current' : 'fx',
            'overdraft_limit' => $limit,
            'opening_balance' => $opening,
            'opening_balance_date' => $opening === null ? null : '2026-01-31',
        ]);
    }

    /** @param list<array{date:string, debit?:string, credit?:string, desc?:string, name?:string, account?:string, raw?:array}> $lines */
    protected function draft(BankAccount $account, string $number, string $date, string $opening, array $lines, ?string $closing = null): StatementDraft
    {
        $draft = new StatementDraft(
            bankCode: $account->bank->code, accountNumber: $account->account_number, iban: $account->iban, currency: $account->currency,
            statementNumber: $number, statementDate: $date, openingBalance: $opening, parser: 'test',
        );
        $debit = '0';
        $credit = '0';
        foreach ($lines as $i => $l) {
            $draft->lines[] = new StatementLineDraft(
                bookingDate: $l['date'], valueDate: $l['date'], bankReference: $l['ref'] ?? sprintf('R%s-%d', $number, $i + 1),
                counterpartyName: $l['name'] ?? null, counterpartyAccount: $l['account'] ?? null,
                description: $l['desc'] ?? null, debit: $l['debit'] ?? '0', credit: $l['credit'] ?? '0', raw: $l['raw'] ?? [],
            );
            $debit = bcadd($debit, $l['debit'] ?? '0', 4);
            $credit = bcadd($credit, $l['credit'] ?? '0', 4);
        }
        $draft->totalDebit = $debit;
        $draft->totalCredit = $credit;
        $draft->closingBalance = $closing ?? bcsub(bcadd($opening, $credit, 4), $debit, 4);

        return $draft;
    }

    protected function importDraft(StatementDraft $draft, BankAccount $account): Statement
    {
        return StatementImportService::make()->stage($draft, $account, null, null, 'upload');
    }
}
