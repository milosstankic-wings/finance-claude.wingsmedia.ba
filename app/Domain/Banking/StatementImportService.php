<?php

namespace App\Domain\Banking;

use App\Domain\Audit\Audit;
use App\Domain\Banking\Dto\StatementDraft;
use App\Domain\Banking\Parsers\ParserRegistry;
use App\Domain\Banking\Pdf\PdfText;
use App\Domain\Money\Money;
use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\Organization;
use App\Models\Statement;
use App\Models\StatementLine;
use App\Models\StoredFile;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Uvoz izvoda: fajl → tekst → parser → račun → staging (Statement + StatementLine) → kontrole → prihvatanje.
 * Idempotentno: isti fajl (hash) ili isti izvod istog sadržaja ne mijenja stanje. Isti broj s drugim sadržajem
 * ide na provjeru. Transakcije nastaju tek prihvatanjem i jedinstvene su po stavci izvoda.
 *
 * Ishod uvoza je u $statement->import_outcome (nije kolona): accepted | needs_review | duplicate | staged.
 */
class StatementImportService
{
    public function __construct(
        private readonly ParserRegistry $parsers,
        private readonly PdfText $pdfText,
        private readonly StatementControls $controls,
        private readonly FxConverter $fx,
        private readonly TransactionClassifier $classifier,
        private readonly Audit $audit,
    ) {}

    public static function make(): self
    {
        return new self(ParserRegistry::default(), PdfText::make(), new StatementControls(), new FxConverter(), new TransactionClassifier(), new Audit());
    }

    /**
     * @param  array<string, mixed>  $meta  dodatni podaci (npr. 'currency' za CSV bez valute)
     *
     * @throws ImportException
     */
    public function import(StoredFile|string $file, ?BankAccount $hint = null, ?User $user = null, string $source = 'upload', array $meta = []): Statement
    {
        $stored = $file instanceof StoredFile ? $file : $this->storeFile($file, $hint, $user, $source);
        if ($stored->duplicateUpload ?? false) {
            $existing = Statement::where('file_id', $stored->id)->first();
            if ($existing) {
                $existing->import_outcome = 'duplicate';

                return $existing;
            }
        }

        $path = $this->absolutePath($stored);
        $text = $this->extractText($path, $stored, $meta);
        $meta += ['filename' => $stored->original_name, 'mime' => $stored->detected_mime ?? $stored->mime, 'currency' => $hint?->currency];
        $parser = $this->parsers->find($text, $meta);
        if ($parser === null) {
            throw new ImportException("Nepoznat format izvoda ({$stored->original_name}). Podržani parseri: ".implode(', ', $this->parsers->names()).'.');
        }
        $draft = $parser->parse($text, $meta);
        if ($draft->currency === null) {
            $draft->currency = $hint?->currency;
        }

        $account = $this->resolveAccount($draft, $hint);

        return $this->stage($draft, $account, $stored, $user, $source);
    }

    /**
     * Fajlovi po datumu i broju izvoda, jer kontrole porede svaki izvod s prethodnim, a nazivi fajlova nisu po redu.
     * Fajl koji se ne može pročitati ide na kraj; grešku prijavi sam uvoz.
     *
     * @param  array<array-key, string>  $paths  putanja po ključu
     * @param  array<array-key, string>  $names  izvorni naziv po istom ključu
     * @return list<array-key> ključevi redom za uvoz
     */
    public function importOrder(array $paths, array $names = []): array
    {
        $order = [];
        foreach ($paths as $key => $path) {
            $name = $names[$key] ?? basename($path);
            try {
                $text = str_ends_with(strtolower($name), '.pdf') ? $this->pdfText->extract($path)->text : '';
                $draft = $text === '' ? null : $this->parsers->find($text, ['filename' => $name])?->parse($text, ['filename' => $name]);
            } catch (\Throwable) {
                $draft = null;
            }
            $order[$key] = [$draft?->statementDate ?? '9999', (int) $draft?->statementNumber, $name];
        }
        asort($order);

        return array_keys($order);
    }

    /**
     * Računi firme koji se pojavljuju na izvodima, a nisu evidentirani. Početno stanje se uzima s najstarijeg izvoda.
     * Izvod čiji naslov ne nosi naziv firme se preskače; valuta koju izvod ne navodi uzima se iz oznake u nazivu fajla.
     *
     * @param  list<string>  $paths
     * @return list<BankAccount>
     */
    public function createMissingAccounts(array $paths): array
    {
        $org = Organization::where('is_default', true)->first() ?? throw new ImportException('Prvo pokreni: php artisan app:setup');
        Bank::ensureDefaults();
        $owner = mb_strtolower(implode(' ', array_slice(preg_split('/\s+/', trim($org->name)), 0, 2)));
        $first = [];
        foreach ($paths as $path) {
            if (! str_ends_with(strtolower($path), '.pdf')) {
                continue;
            }
            try {
                $text = $this->pdfText->extract($path)->text;
                $draft = $this->parsers->find($text, ['filename' => basename($path)])?->parse($text, ['filename' => basename($path)]);
            } catch (\Throwable) {
                continue; // grešku prijavi sam uvoz
            }
            $currency = $draft?->currency ?? (preg_match('/_(BAM|EUR|USD)_/', basename($path), $m) ? $m[1] : null);
            if ($draft?->accountNumber === null || $draft->openingBalance === null || $currency === null || ! str_contains(mb_strtolower($text), $owner)) {
                continue;
            }
            $key = preg_replace('/[^0-9A-Z]/i', '', $draft->accountNumber).$currency;
            if (! isset($first[$key]) || $draft->statementDate < $first[$key][0]->statementDate) {
                $first[$key] = [$draft, $currency];
            }
        }
        $created = [];
        foreach ($first as [$draft, $currency]) {
            $bank = Bank::where('code', $draft->bankCode)->firstOrFail();
            $plain = fn (string $n): string => preg_replace('/[^0-9A-Z]/i', '', $n);
            if (BankAccount::where('currency', $currency)->get()->contains(fn (BankAccount $a) => $plain((string) $a->account_number) === $plain($draft->accountNumber))) {
                continue;
            }
            $account = BankAccount::create([
                'organization_id' => $org->id, 'bank_id' => $bank->id, 'name' => $bank->name.' '.($currency === 'BAM' ? 'KM' : $currency),
                'account_number' => $draft->accountNumber, 'iban' => $draft->normalizedIban(), 'currency' => $currency,
                'type' => $currency === 'BAM' ? 'current' : 'fx', 'overdraft_limit' => '0',
                'opening_balance' => $draft->openingBalance, 'opening_balance_date' => Carbon::parse($draft->statementDate)->subDay()->toDateString(),
            ]);
            $this->audit->record('bank_account.created', $account, null, ['source' => 'statement'], 'Račun otvoren prema izvodu');
            $created[] = $account;
        }

        return $created;
    }

    /** Upis nacrta u staging, kontrole i (ako sve prođe) prihvatanje. Javno radi testova i uvoza iz drugih izvora. */
    public function stage(StatementDraft $draft, BankAccount $account, ?StoredFile $stored, ?User $user, string $source = 'upload'): Statement
    {
        $fiscalYear = $draft->fiscalYear();
        if ($fiscalYear === null || $draft->statementNumber === null) {
            throw new ImportException('Izvod nema broj ili datum: ne može se evidentirati.');
        }
        $contentHash = $draft->contentHash();

        return DB::transaction(function () use ($draft, $account, $stored, $user, $source, $fiscalYear, $contentHash) {
            $sameNumber = Statement::query()
                ->where('bank_account_id', $account->id)
                ->where('fiscal_year', $fiscalYear)
                ->where('statement_number', $draft->statementNumber)
                ->lockForUpdate()
                ->get();

            $exact = $sameNumber->firstWhere('content_hash', $contentHash);
            if ($exact !== null) {
                $exact->import_outcome = 'duplicate';
                $this->audit->record('statement.duplicate_ignored', $exact, null, ['file_id' => $stored?->id], 'Isti izvod već postoji, stanje nepromijenjeno', $user?->id);

                return $exact;
            }

            $previous = Statement::query()
                ->where('bank_account_id', $account->id)
                ->where('fiscal_year', $fiscalYear)
                ->where('status', 'accepted')
                ->where(function ($q) use ($draft) {
                    $q->whereDate('statement_date', '<', $draft->statementDate)
                        ->orWhere(fn ($q2) => $q2->whereDate('statement_date', $draft->statementDate)->where('statement_number', '<', $draft->statementNumber));
                })
                ->orderByDesc('statement_date')
                ->orderByDesc(DB::raw('length(statement_number)'))
                ->orderByDesc('statement_number')
                ->first();

            $results = $this->controls->run($draft, $account, $previous);
            if ($sameNumber->isNotEmpty()) {
                $results[] = [
                    'code' => 'same_number_different_content', 'ok' => false,
                    'message' => 'Izvod s istim brojem već postoji, a sadržaj je drugačiji: potrebna provjera.',
                    'expected' => $sameNumber->first()->content_hash, 'actual' => $contentHash,
                ];
            }
            foreach ($draft->warnings as $w) {
                $results[] = ['code' => 'parser_warning', 'ok' => null, 'message' => $w, 'expected' => null, 'actual' => null];
            }

            $statement = Statement::create([
                'bank_account_id' => $account->id,
                'file_id' => $stored?->id,
                'statement_number' => $draft->statementNumber,
                'fiscal_year' => $fiscalYear,
                'statement_date' => $draft->statementDate ?? $draft->periodTo,
                'opening_balance' => $draft->openingBalance,
                'closing_balance' => $draft->closingBalance,
                'total_debit' => $draft->totalDebit,
                'total_credit' => $draft->totalCredit,
                'credit_limit' => $draft->meta['credit_limit'] ?? null,
                'credit_drawn' => $draft->meta['credit_drawn'] ?? $this->sweptLoanDebt($draft, $previous),
                'parser' => $draft->parser,
                'source' => $source,
                'status' => 'staged',
                'control_results' => $results,
                'content_hash' => $contentHash,
                'imported_by' => $user?->id,
            ]);
            foreach ($draft->lines as $i => $line) {
                $data = $line->toArray();
                $data['raw'] = ($data['raw'] ?? []) + ['opening_balance_bam' => $draft->meta['opening_balance_bam'] ?? null];
                StatementLine::create(['statement_id' => $statement->id, 'line_no' => $i + 1] + $data + ['debit' => $data['debit'] ?? '0', 'credit' => $data['credit'] ?? '0']);
            }

            if (StatementControls::autoAcceptable($results)) {
                $this->accept($statement, $user);
                $statement->import_outcome = 'accepted';
            } else {
                $statement->status = 'needs_review';
                $statement->save();
                $statement->import_outcome = 'needs_review';
            }
            $this->audit->record('statement.imported', $statement, null, ['status' => $statement->status, 'lines' => count($draft->lines)], null, $user?->id);

            return $statement;
        });
    }

    /**
     * Dug po okvirnom kreditu NLB Banja Luka. Banka svaki dan sama povuče ili vrati kredit, pa račun stane na nulu, a dug se
     * na izvodu ne piše. Kad je na računu ostalo novca, kredit je vraćen i dug je nula; od tog dana dug je zbir povlačenja i
     * vraćanja. Prije prvog takvog dana dug je nepoznat (null).
     */
    private function sweptLoanDebt(StatementDraft $draft, ?Statement $previous): ?string
    {
        if ($draft->parser !== 'nlb_promet_pdf_v1' || $draft->closingBalance === null) {
            return null;
        }
        if (Money::cmp($draft->closingBalance, '0') > 0) {
            return '0.0000';
        }
        if ($previous?->credit_drawn === null) {
            return null;
        }
        $debt = $previous->credit_drawn;
        foreach ($draft->lines as $line) {
            if (str_contains(mb_strtolower((string) $line->description), 'okvirn')) {
                $debt = Money::add($debt, Money::sub($line->credit ?? '0', $line->debit ?? '0'));
            }
        }

        return Money::max('0', $debt);
    }

    /** Prihvatanje izvoda: transakcije po stavci, idempotentno (unique statement_line_id). */
    public function accept(Statement $statement, ?User $user = null, bool $force = false): Statement
    {
        if ($statement->status === 'accepted') {
            return $statement;
        }
        if (! $force && ! StatementControls::allPassed($statement->control_results ?? [])) {
            throw new ImportException('Izvod ima neuspjele kontrole; prihvatanje traži izričitu potvrdu (force) nakon pregleda.');
        }
        $account = $statement->bankAccount;

        return DB::transaction(function () use ($statement, $account, $user, $force) {
            foreach ($statement->lines()->orderBy('line_no')->get() as $line) {
                if (Transaction::where('statement_line_id', $line->id)->exists()) {
                    continue;
                }
                $amount = Money::sub($line->credit ?? '0', $line->debit ?? '0');
                $bookedOn = $line->booking_date?->toDateString() ?? $statement->statement_date->toDateString();
                $bamFromStatement = null;
                $raw = $line->raw ?? [];
                if (isset($raw['debit_bam']) || isset($raw['credit_bam'])) {
                    $bamFromStatement = Money::sub($raw['credit_bam'] ?? '0', $raw['debit_bam'] ?? '0');
                }
                $fx = $this->fx->toBam($amount, $account->currency, $bookedOn, $bamFromStatement);
                $tx = new Transaction([
                    'organization_id' => $account->organization_id,
                    'bank_account_id' => $account->id,
                    'statement_id' => $statement->id,
                    'statement_line_id' => $line->id,
                    'booked_on' => $bookedOn,
                    'value_date' => $line->value_date?->toDateString(),
                    'amount' => $amount,
                    'currency' => $account->currency,
                    'amount_bam' => $fx['amount_bam'],
                    'fx_rate' => $fx['fx_rate'],
                    'counterparty_name' => $line->counterparty_name,
                    'counterparty_account' => $line->counterparty_account,
                    'reference' => $line->payment_reference ?? $line->bank_reference,
                    'description' => $line->description,
                    'source_type' => 'statement',
                ]);
                $this->classifier->apply($tx);
                $tx->save();
            }
            $statement->status = 'accepted';
            $statement->accepted_at = now();
            $statement->accepted_by = $user?->id;
            $statement->save();
            $this->audit->record('statement.accepted', $statement, null, ['forced' => $force], $force ? 'Prihvaćeno nakon ručnog pregleda' : null, $user?->id);

            return $statement;
        });
    }

    /** Račun po broju računa, IBAN-u ili (uz nagovještaj) valuti. Nepoznat račun je greška, ne pogađanje. */
    public function resolveAccount(StatementDraft $draft, ?BankAccount $hint): BankAccount
    {
        $query = BankAccount::query()->where('is_active', true);
        $candidates = collect();
        if ($draft->accountNumber !== null) {
            // isti račun se piše s crticama i bez njih
            $plain = fn (?string $n) => strtoupper(preg_replace('/[^0-9A-Z]/i', '', (string) $n));
            $candidates = (clone $query)->get()->filter(fn (BankAccount $a) => $plain($a->account_number) === $plain($draft->accountNumber));
        }
        if ($candidates->isEmpty() && $draft->normalizedIban() !== null) {
            $iban = $draft->normalizedIban();
            $candidates = (clone $query)->get()->filter(fn (BankAccount $a) => strtoupper(str_replace(' ', '', (string) $a->iban)) === $iban);
        }
        if ($draft->currency !== null && $candidates->count() > 1) {
            $candidates = $candidates->where('currency', $draft->currency);
        }
        if ($candidates->count() === 1) {
            $found = $candidates->first();
            if ($hint !== null && $hint->id !== $found->id) {
                throw new ImportException("Izvod pripada računu {$found->name} ({$found->account_number}), a ne računu {$hint->name}.");
            }

            return $found;
        }
        if ($candidates->count() > 1) {
            throw new ImportException('Više računa odgovara izvodu: navedi račun eksplicitno.');
        }
        if ($hint !== null) {
            if ($draft->currency !== null && $draft->currency !== $hint->currency) {
                throw new ImportException("Valuta izvoda ({$draft->currency}) ne odgovara računu {$hint->name} ({$hint->currency}).");
            }

            return $hint;
        }
        $id = $draft->accountNumber ?? $draft->iban ?? '(bez broja)';
        throw new ImportException("Nepoznat račun $id: dodaj račun u Postavkama ili navedi račun pri uvozu.");
    }

    private function extractText(string $path, StoredFile $stored, array $meta): string
    {
        $mime = $stored->detected_mime ?? $stored->mime;
        if ($mime === 'application/pdf' || str_ends_with(strtolower($path), '.pdf')) {
            $result = $this->pdfText->extract($path);
            $stored->forceFill(['quarantine_note' => 'pdf_text:'.$result->extractor])->saveQuietly();

            return $result->text;
        }
        $text = file_get_contents($path);
        if ($text === false) {
            throw new ImportException("Fajl nije čitljiv: $path");
        }
        if (! mb_check_encoding($text, 'UTF-8')) {
            $converted = @iconv('CP1250', 'UTF-8//IGNORE', $text);
            $text = $converted === false ? $text : $converted;
        }

        return $text;
    }

    /** Original pod nasumičnim ključem na privatnom disku, SHA-256, izvor (codex 4.1.1). Isti hash ne pravi nov zapis. */
    private function storeFile(string $path, ?BankAccount $hint, ?User $user, string $source): StoredFile
    {
        if (! is_file($path)) {
            throw new ImportException("Fajl ne postoji: $path");
        }
        $organizationId = $hint?->organization_id ?? $user?->organization_id ?? BankAccount::query()->value('organization_id');
        if ($organizationId === null) {
            throw new ImportException('Nije moguće odrediti organizaciju za uvoz izvoda.');
        }
        $sha = hash_file('sha256', $path);
        $existing = StoredFile::where('organization_id', $organizationId)->where('sha256', $sha)->first();
        if ($existing) {
            $existing->duplicateUpload = true;

            return $existing;
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION)) ?: 'bin';
        $key = 'statements/'.date('Y/m').'/'.Str::random(40).'.'.$ext;
        $disk = Storage::disk($this->diskName());
        $disk->put($key, file_get_contents($path));
        $finfo = new \finfo(FILEINFO_MIME_TYPE);

        return StoredFile::create([
            'organization_id' => $organizationId,
            'storage_key' => $key,
            'original_name' => basename($path),
            'mime' => $finfo->file($path) ?: 'application/octet-stream',
            'detected_mime' => $finfo->file($path) ?: null,
            'size' => filesize($path),
            'sha256' => $sha,
            'source' => $source,
            'quarantine_status' => 'clean',
            'uploaded_by' => $user?->id,
        ]);
    }

    private function absolutePath(StoredFile $stored): string
    {
        return Storage::disk($this->diskName())->path($stored->storage_key);
    }

    private function diskName(): string
    {
        return config('documents.disk') ?? 'local';
    }
}
