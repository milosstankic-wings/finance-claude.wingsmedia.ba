<?php

namespace App\Domain\Courier;

use App\Domain\Audit\Audit;
use App\Domain\Inventory\SpreadsheetReader;
use App\Domain\Invoices\AllocationService;
use App\Domain\Invoices\InvoiceNumber;
use App\Domain\Invoices\InvoiceStatus;
use App\Domain\Invoices\OpenAmount;
use App\Domain\Money\Money;
use App\Domain\Partners\PartnerService;
use App\Models\CourierImport;
use App\Models\CourierSettlement;
use App\Models\CourierShipment;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Partner;
use App\Models\StoredFile;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Kuriri (codex 5): pošiljka → otkup → dostava/povrat → obračun (provizija) → uplata na račun, kao jedan lanac.
 * Uvoz pošiljki veže pošiljku za fakturu kupca (referenca, broj narudžbe ili kupac + iznos). Uvoz obračuna zatvara fakturu
 * kupca otkupom (dokumentovana gotovina, dokaz je broj obračuna) i otvara potraživanje od kurira na neto iznos; uplata
 * kurira zatvara to potraživanje. Isporučeno, a bez obračuna ostaje vidljivo kao „nedoznačeno“.
 */
class CourierService
{
    public function __construct(
        private readonly SpreadsheetReader $reader,
        private readonly AllocationService $allocations,
        private readonly PartnerService $partners,
        private readonly Audit $audit,
    ) {}

    /** Izvoz pošiljki iz portala kurira ili webshopa. Idempotentno po fajlu i broju pošiljke (ponovni uvoz ažurira status i datume). */
    public function importShipments(string $path, Organization $organization, string $courier, ?User $user, ?string $originalName = null): CourierImport
    {
        return $this->runImport($path, $organization, $courier, 'shipments', $user, $originalName, function (array $rows, array $map, CourierImport $import) use ($organization, $courier) {
            if (! isset($map['shipment_number'])) {
                throw new RuntimeException('Fajl mora imati kolonu broja pošiljke. Prepoznate kolone: '.implode(', ', array_keys($map)));
            }
            $stats = ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'unmatched' => 0];
            foreach ($rows as $row) {
                $r = $this->row($row, $map);
                if ($r['shipment_number'] === '') {
                    $stats['skipped']++;

                    continue;
                }
                $status = $this->status($r['status'], $r);
                $attrs = array_filter([
                    'reference' => $r['reference'] ?: null, 'recipient_name' => $r['recipient'] ?: null, 'cod_amount' => $r['cod_amount'],
                    'shipped_on' => $r['shipped_on'], 'delivered_on' => $r['delivered_on'], 'returned_on' => $r['returned_on'], 'status' => $status,
                ], fn ($v) => $v !== null);
                $shipment = CourierShipment::where('organization_id', $organization->id)->where('courier', $courier)->where('shipment_number', $r['shipment_number'])->first();
                if ($shipment) {
                    $shipment->fill($attrs);
                    if ($shipment->isDirty()) {
                        $shipment->save();
                        $stats['updated']++;
                    } else {
                        $stats['skipped']++;
                    }
                } else {
                    $shipment = CourierShipment::create($attrs + ['organization_id' => $organization->id, 'courier' => $courier, 'shipment_number' => $r['shipment_number'], 'source' => 'shipments', 'courier_import_id' => $import->id, 'status' => $status]);
                    $stats['imported']++;
                }
                if ($shipment->invoice_id === null && $shipment->match_status !== 'ignored') {
                    $this->matchInvoice($shipment);
                }
                if ($shipment->invoice_id === null && $shipment->match_status !== 'ignored') {
                    $stats['unmatched']++;
                }
            }

            return $stats;
        });
    }

    /**
     * Obračun kurira: redovi su pošiljke s naplaćenim iznosom i provizijom. Neto = naplaćeno − provizija; ako je unesen neto iz
     * dokumenta i razlikuje se, obračun je u neslaganju. Zatvara fakture kupaca otkupom i otvara potraživanje od kurira.
     */
    public function importSettlement(string $path, Organization $organization, string $courier, string $number, Carbon $settledOn, ?string $declaredNet, ?User $user, ?string $originalName = null): CourierImport
    {
        if ($user === null) {
            throw new RuntimeException('Uvoz obračuna traži korisnika (raspodjele nose potpis).');
        }

        return $this->runImport($path, $organization, $courier, 'settlement', $user, $originalName, function (array $rows, array $map, CourierImport $import) use ($organization, $courier, $number, $settledOn, $declaredNet, $user) {
            if (! isset($map['shipment_number']) || ! isset($map['cod_amount'])) {
                throw new RuntimeException('Obračun mora imati kolonu broja pošiljke i naplaćenog iznosa. Prepoznate kolone: '.implode(', ', array_keys($map)));
            }
            if (CourierSettlement::where('organization_id', $organization->id)->where('courier', $courier)->where('number', $number)->exists()) {
                throw new RuntimeException(sprintf('Obračun %s već postoji; ništa nije promijenjeno.', $number));
            }
            $stats = ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'unmatched' => 0];

            return DB::transaction(function () use ($rows, $map, $import, $organization, $courier, $number, $settledOn, $declaredNet, $user, &$stats) {
                $settlement = CourierSettlement::create([
                    'organization_id' => $organization->id, 'courier' => $courier, 'number' => $number, 'settled_on' => $settledOn->toDateString(), 'currency' => 'BAM',
                    'net_amount' => '0', 'declared_net_amount' => $declaredNet, 'file_id' => $import->file_id, 'created_by' => $user->id,
                ]);
                $collected = '0';
                $commission = '0';
                $count = 0;
                $notes = [];
                $minDate = null;
                $maxDate = null;
                foreach ($rows as $row) {
                    $r = $this->row($row, $map);
                    if ($r['shipment_number'] === '' || $r['cod_amount'] === null) {
                        $stats['skipped']++;

                        continue;
                    }
                    $shipment = CourierShipment::where('organization_id', $organization->id)->where('courier', $courier)->where('shipment_number', $r['shipment_number'])->first();
                    if ($shipment && $shipment->settlement_id !== null && $shipment->settlement_id !== $settlement->id) {
                        $notes[] = sprintf('Pošiljka %s već je u obračunu %s.', $shipment->shipment_number, $shipment->settlement->number);
                        $stats['skipped']++;

                        continue;
                    }
                    if (! $shipment) {
                        $shipment = CourierShipment::create([
                            'organization_id' => $organization->id, 'courier' => $courier, 'shipment_number' => $r['shipment_number'], 'reference' => $r['reference'] ?: null, 'recipient_name' => $r['recipient'] ?: null,
                            'status' => 'delivered', 'delivered_on' => $r['delivered_on'], 'source' => 'settlement', 'courier_import_id' => $import->id, 'match_note' => 'Pošiljka nije bila u izvozu pošiljki; nastala iz obračuna.',
                        ]);
                        $this->matchInvoice($shipment);
                        $stats['imported']++;
                    } else {
                        $stats['updated']++;
                    }
                    $fee = $r['commission'] ?? '0';
                    $discrepancy = null;
                    if ($shipment->cod_amount !== null && Money::cmp(Money::abs(Money::sub((string) $shipment->cod_amount, $r['cod_amount'])), '0.005') > 0) {
                        $discrepancy = sprintf('Otkup po pošiljci %s, po obračunu %s.', Money::format((string) $shipment->cod_amount), Money::format($r['cod_amount']));
                    }
                    if ($shipment->status === 'returned' && Money::cmp($r['cod_amount'], '0') > 0) {
                        $discrepancy = 'Pošiljka je vraćena, a obračun ima naplaćen iznos.';
                    }
                    $shipment->forceFill([
                        'settlement_id' => $settlement->id, 'settled_amount' => $r['cod_amount'], 'commission_amount' => $fee, 'discrepancy' => $discrepancy,
                        'status' => $shipment->status === 'returned' ? 'returned' : 'delivered', 'delivered_on' => $shipment->delivered_on ?? $r['delivered_on'] ?? $settledOn->toDateString(),
                    ])->save();
                    if ($discrepancy) {
                        $notes[] = sprintf('%s: %s', $shipment->shipment_number, $discrepancy);
                    }
                    $collected = Money::add($collected, $r['cod_amount']);
                    $commission = Money::add($commission, $fee);
                    $count++;
                    $d = $shipment->delivered_on;
                    $minDate = $d && ($minDate === null || $d->lt($minDate)) ? $d : $minDate;
                    $maxDate = $d && ($maxDate === null || $d->gt($maxDate)) ? $d : $maxDate;
                    if ($shipment->invoice_id === null) {
                        $stats['unmatched']++;
                    }
                }
                $net = Money::sub($collected, $commission);
                $status = 'open';
                if ($declaredNet !== null && Money::cmp(Money::abs(Money::sub($declaredNet, $net)), '0.005') > 0) {
                    $notes[] = sprintf('Neto po dokumentu %s, po stavkama %s.', Money::format($declaredNet), Money::format($net));
                    $status = 'discrepancy';
                }
                $settlement->forceFill([
                    'collected_amount' => $collected, 'commission_amount' => $commission, 'net_amount' => $net, 'shipment_count' => $count,
                    'period_start' => $minDate?->toDateString(), 'period_end' => $maxDate?->toDateString(), 'status' => $status, 'note' => $notes ? implode("\n", $notes) : null,
                ])->save();
                $this->bookSettlement($settlement, $user);
                $this->flagCommission($settlement);
                $this->audit->record('courier.settlement.imported', $settlement, null, ['number' => $number, 'net' => $net, 'shipments' => $count, 'status' => $status], null, $user->id);

                return $stats;
            });
        });
    }

    /** Otkup zatvara fakturu kupca kao dokumentovanu gotovinu (dokaz: obračun); neto obračuna postaje potraživanje od kurira. */
    private function bookSettlement(CourierSettlement $settlement, User $user): void
    {
        foreach ($settlement->shipments()->with('invoice')->get() as $shipment) {
            if ($shipment->invoice === null || $shipment->cod_allocated || $shipment->settled_amount === null || Money::cmp((string) $shipment->settled_amount, '0') <= 0) {
                continue;
            }
            $invoice = $shipment->invoice;
            if (in_array($invoice->status, InvoiceStatus::CLOSED, true)) {
                $shipment->forceFill(['discrepancy' => trim(($shipment->discrepancy ?? '').' Faktura je zatvorena; otkup nije knjižen.')])->save();

                continue;
            }
            $open = OpenAmount::of($invoice);
            $amount = Money::min($open, (string) $shipment->settled_amount);
            if (Money::cmp($amount, '0') <= 0) {
                $shipment->forceFill(['discrepancy' => trim(($shipment->discrepancy ?? '').' Faktura je već plaćena; otkup je višak.')])->save();

                continue;
            }
            $this->allocations->cash($invoice, $amount, $user, sprintf('%s obračun %s, pošiljka %s', $this->courierName($settlement->courier), $settlement->number, $shipment->shipment_number));
            $note = Money::cmp($amount, (string) $shipment->settled_amount) < 0 ? sprintf(' Otkup %s veći od otvorenog %s.', Money::format((string) $shipment->settled_amount), Money::format($amount)) : '';
            $shipment->forceFill(['cod_allocated' => true, 'discrepancy' => trim(($shipment->discrepancy ?? '').$note) ?: null])->save();
        }
        if (Money::cmp((string) $settlement->net_amount, '0') > 0 && $settlement->invoice_id === null) {
            $courier = $this->courierPartner($settlement->organization_id, $settlement->courier, $user);
            $invoice = Invoice::create([
                'organization_id' => $settlement->organization_id, 'partner_id' => $courier->id, 'direction' => 'receivable', 'type' => 'invoice',
                'number' => $settlement->number, 'normalized_number' => InvoiceNumber::normalize($settlement->number), 'fiscal_year' => (int) $settlement->settled_on->format('Y'),
                'issue_date' => $settlement->settled_on->toDateString(), 'due_date' => $settlement->settled_on->copy()->addDays((int) config('courier.payment_days', 3))->toDateString(),
                'currency' => $settlement->currency, 'gross_amount' => (string) $settlement->net_amount, 'status' => InvoiceStatus::APPROVED, 'is_probable' => false, 'version' => 1, 'lock_version' => 1,
                'order_reference' => 'obracun:'.$settlement->number,
            ]);
            $settlement->forceFill(['invoice_id' => $invoice->id])->save();
            $this->audit->record('invoice.created_from_courier', $invoice, null, ['number' => $invoice->number, 'gross_amount' => $invoice->gross_amount], null, $user->id);
        }
    }

    /** Provizija po pošiljci iznad prosjeka × faktor (iz ranijih obračuna) označava se; bez istorije nema poređenja. */
    private function flagCommission(CourierSettlement $settlement): void
    {
        $history = CourierShipment::where('organization_id', $settlement->organization_id)->where('courier', $settlement->courier)->whereNotNull('commission_amount')->where('settlement_id', '!=', $settlement->id)
            ->selectRaw('sum(commission_amount) as fee, sum(settled_amount) as col, count(*) as n')->first();
        if (! $history || (int) $history->n < 10 || Money::cmp((string) $history->col, '0') <= 0) {
            return;
        }
        $avgRate = Money::div((string) $history->fee, (string) $history->col, 6);
        $limit = Money::mul($avgRate, (string) config('courier.commission_alert_factor', '1.5'));
        foreach ($settlement->shipments as $s) {
            if ($s->settled_amount !== null && Money::cmp((string) $s->settled_amount, '0') > 0 && $s->commission_amount !== null && Money::cmp(Money::div((string) $s->commission_amount, (string) $s->settled_amount, 6), $limit) > 0) {
                $s->forceFill(['discrepancy' => trim(($s->discrepancy ?? '').sprintf(' Provizija %s iznad očekivane (%s%% prosjek).', Money::format((string) $s->commission_amount), Money::round(Money::mul($avgRate, '100'), 1)))])->save();
            }
        }
    }

    /** Veže pošiljku za izlaznu fakturu: referenca = broj fakture ili broj narudžbe; inače kupac po imenu + otvoreni iznos = otkup. */
    public function matchInvoice(CourierShipment $shipment): ?Invoice
    {
        $query = fn () => Invoice::where('organization_id', $shipment->organization_id)->where('direction', 'receivable')->where('type', 'invoice')->whereNotIn('status', InvoiceStatus::CLOSED);
        $candidates = collect();
        if ($shipment->reference) {
            $norm = InvoiceNumber::normalize($shipment->reference);
            $candidates = $query()->where(fn ($q) => $q->where('normalized_number', $norm)->orWhere('order_reference', $shipment->reference))->get();
        }
        if ($candidates->isEmpty() && $shipment->recipient_name && $shipment->cod_amount !== null) {
            $name = PartnerService::normalizeName($shipment->recipient_name);
            $partner = Partner::where('organization_id', $shipment->organization_id)->where('normalized_name', $name)->first();
            if ($partner) {
                $candidates = $query()->where('partner_id', $partner->id)->get()->filter(fn ($i) => Money::cmp(Money::abs(Money::sub(OpenAmount::of($i), (string) $shipment->cod_amount)), '0.005') <= 0)->values();
                $shipment->partner_id = $partner->id;
            }
        }
        if ($candidates->count() === 1) {
            $invoice = $candidates->first();
            $shipment->forceFill(['invoice_id' => $invoice->id, 'partner_id' => $invoice->partner_id, 'match_status' => 'matched', 'match_note' => null])->save();
            if (! str_contains((string) $shipment->shipment_number, 'obracun') && $invoice->partner_id) {
                Partner::whereKey($invoice->partner_id)->where('is_customer', false)->update(['is_customer' => true]);
            }

            return $invoice;
        }
        $shipment->forceFill(['match_status' => 'unmatched', 'match_note' => $candidates->count() > 1 ? 'Više faktura odgovara referenci; veži ručno.' : ($shipment->reference ? 'Nema otvorene izlazne fakture s tom referencom.' : 'Bez reference; nema kupca s tim imenom i iznosom.')])->save();

        return null;
    }

    public function linkManually(CourierShipment $shipment, Invoice $invoice, User $by): void
    {
        if ($invoice->direction !== 'receivable') {
            throw new RuntimeException('Pošiljka se veže samo za izlaznu fakturu.');
        }
        $shipment->forceFill(['invoice_id' => $invoice->id, 'partner_id' => $invoice->partner_id, 'match_status' => 'matched', 'match_note' => 'Ručno vezano'])->save();
        $this->audit->record('courier.shipment.linked', $shipment, null, ['invoice_id' => $invoice->id], null, $by->id);
        if ($shipment->settlement_id && ! $shipment->cod_allocated) {
            $this->bookSettlement($shipment->settlement, $by);
        }
    }

    public function ignoreShipment(CourierShipment $shipment, User $by, string $reason): void
    {
        $shipment->forceFill(['match_status' => 'ignored', 'match_note' => $reason])->save();
        $this->audit->record('courier.shipment.ignored', $shipment, null, null, $reason, $by->id);
    }

    /** Uplata kurira: promet u korist, isti iznos kao neto obračuna, poslije datuma obračuna, opis/partner spominje kurira ili broj obračuna. */
    public function matchPayments(Organization $organization, User $by): int
    {
        $n = 0;
        foreach (CourierSettlement::where('organization_id', $organization->id)->whereNull('transaction_id')->whereNotNull('invoice_id')->with('invoice')->get() as $settlement) {
            $invoice = $settlement->invoice;
            if ($invoice === null) {
                continue;
            }
            if (Money::cmp(OpenAmount::of($invoice), '0') <= 0) {
                $tx = \App\Models\Allocation::where('invoice_id', $invoice->id)->whereNotNull('transaction_id')->value('transaction_id');
                $settlement->forceFill(['transaction_id' => $tx, 'status' => 'paid'])->save();
                $n++;

                continue;
            }
            $name = Str::of($this->courierName($settlement->courier))->ascii()->lower()->replace(' ', '')->toString();
            $tx = Transaction::where('organization_id', $organization->id)->where('currency', $settlement->currency)->where('amount', '>', 0)
                ->whereIn('match_status', ['unmatched', 'suggested'])->whereDate('booked_on', '>=', $settlement->settled_on->copy()->subDay()->toDateString())
                ->whereBetween('amount', [Money::sub((string) $settlement->net_amount, '0.005'), Money::add((string) $settlement->net_amount, '0.005')])->get()
                ->filter(function ($t) use ($name, $settlement) {
                    $hay = Str::of(($t->counterparty_name ?? '').' '.($t->description ?? '').' '.($t->reference ?? ''))->ascii()->lower()->replace(' ', '')->toString();

                    return str_contains($hay, $name) || str_contains($hay, Str::of($settlement->number)->ascii()->lower()->replace(' ', '')->toString());
                });
            if ($tx->count() !== 1) {
                continue;
            }
            $t = $tx->first();
            $this->allocations->allocatePayment($invoice, $t, (string) $settlement->net_amount, $by, 'Uplata kurira po obračunu '.$settlement->number);
            $t->forceFill(['match_status' => 'matched'])->save();
            $settlement->forceFill(['transaction_id' => $t->id, 'status' => 'paid'])->save();
            $n++;
        }

        return $n;
    }

    public function courierName(string $courier): string
    {
        return config('courier.couriers.'.$courier, $courier);
    }

    private function courierPartner(int $organizationId, string $courier, ?User $by): Partner
    {
        return $this->partners->findOrCreate(Organization::findOrFail($organizationId), ['name' => $this->courierName($courier), 'is_customer' => true, 'is_supplier' => true], $by);
    }

    private function runImport(string $path, Organization $organization, string $courier, string $profile, ?User $user, ?string $originalName, callable $body): CourierImport
    {
        $sha = hash_file('sha256', $path);
        $file = StoredFile::where('organization_id', $organization->id)->where('sha256', $sha)->first();
        if ($file && CourierImport::where('file_id', $file->id)->where('status', 'done')->exists()) {
            return CourierImport::create(['organization_id' => $organization->id, 'file_id' => $file->id, 'courier' => $courier, 'profile' => $profile, 'status' => 'duplicate', 'created_by' => $user?->id]);
        }
        $file ??= $this->store($path, $organization, $user, $sha, $originalName);
        $import = CourierImport::create(['organization_id' => $organization->id, 'file_id' => $file->id, 'courier' => $courier, 'profile' => $profile, 'status' => 'done', 'created_by' => $user?->id]);
        try {
            $data = $this->reader->read($path);
            $map = $this->columnMap($data['headers']);
            $stats = $body($data['rows'], $map, $import);
            $import->forceFill($stats + ['row_count' => count($data['rows'])])->save();
            $this->audit->record('courier.import', $import, null, $stats + ['courier' => $courier, 'profile' => $profile], null, $user?->id);
        } catch (\Throwable $e) {
            $import->forceFill(['status' => 'failed', 'error' => Str::limit($e->getMessage(), 490)])->save();
            throw $e;
        }

        return $import;
    }

    /** @return array<string, string> */
    public function columnMap(array $headers): array
    {
        $map = [];
        foreach (config('courier.columns', []) as $key => $synonyms) {
            foreach ($synonyms as $s) {
                $n = SpreadsheetReader::normalize($s);
                if (in_array($n, $headers, true) && ! in_array($n, $map, true)) {
                    $map[$key] = $n;
                    break;
                }
            }
        }

        return $map;
    }

    private function row(array $row, array $map): array
    {
        $get = fn ($k) => isset($map[$k]) ? trim((string) ($row[$map[$k]] ?? '')) : '';
        $money = fn ($v) => $v === '' ? null : Money::parse($v);

        return [
            'shipment_number' => $get('shipment_number'), 'reference' => $get('reference'), 'recipient' => $get('recipient'), 'cod_amount' => $money($get('cod_amount')),
            'status' => $get('status'), 'shipped_on' => $this->date($get('shipped_on')), 'delivered_on' => $this->date($get('delivered_on')), 'returned_on' => $this->date($get('returned_on')),
            'commission' => $money($get('commission')), 'settlement_number' => $get('settlement_number'), 'settled_on' => $this->date($get('settled_on')),
        ];
    }

    private function status(string $text, array $r): string
    {
        if ($r['returned_on']) {
            return 'returned';
        }
        $v = SpreadsheetReader::normalize($text);
        foreach (config('courier.statuses', []) as $status => $words) {
            foreach ($words as $w) {
                if ($v !== '' && str_starts_with($v, SpreadsheetReader::normalize($w))) {
                    return $status;
                }
            }
        }

        return $r['delivered_on'] ? 'delivered' : ($r['shipped_on'] ? 'shipped' : 'unknown');
    }

    private function date(string $text): ?string
    {
        if ($text === '') {
            return null;
        }
        foreach (['Y-m-d', 'd.m.Y', 'd.m.Y.', 'd/m/Y', 'Y-m-d H:i:s', 'd.m.Y H:i', 'd.m.y'] as $f) {
            try {
                $d = Carbon::createFromFormat($f, $text);
                if ($d !== false && $d->format($f) === $text) {
                    return $d->toDateString();
                }
            } catch (\Throwable) {
                continue;
            }
        }
        try {
            return Carbon::parse($text)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function store(string $path, Organization $organization, ?User $user, string $sha, ?string $originalName): StoredFile
    {
        $ext = strtolower(pathinfo($originalName ?? $path, PATHINFO_EXTENSION)) ?: 'bin';
        $key = 'courier/'.date('Y/m').'/'.Str::random(40).'.'.$ext;
        Storage::disk(config('documents.disk', 'private_documents'))->put($key, file_get_contents($path));
        $finfo = new \finfo(FILEINFO_MIME_TYPE);

        return StoredFile::create([
            'organization_id' => $organization->id, 'storage_key' => $key, 'original_name' => $originalName ?? basename($path),
            'mime' => $finfo->file($path) ?: 'application/octet-stream', 'detected_mime' => $finfo->file($path) ?: null, 'size' => filesize($path), 'sha256' => $sha,
            'source' => 'courier', 'quarantine_status' => 'clean', 'uploaded_by' => $user?->id,
        ]);
    }
}
