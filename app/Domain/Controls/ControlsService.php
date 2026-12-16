<?php

namespace App\Domain\Controls;

use App\Domain\Invoices\InvoiceStatus;
use App\Domain\Invoices\InvoiceType;
use App\Domain\Invoices\OpenAmount;
use App\Domain\Money\Money;
use App\Domain\Reconciliation\PaymentMatcher;
use App\Domain\Settings\Settings;
use App\Models\BankAccount;
use App\Models\Document;
use App\Models\ErpDiscrepancy;
use App\Models\ForecastError;
use App\Models\ForecastSnapshot;
use App\Models\IntegrationHealth;
use App\Models\Invoice;
use App\Models\JobRun;
use App\Models\OcrJob;
use App\Models\Organization;
use App\Models\PartnerBankAccount;
use App\Models\PeriodLock;
use App\Models\Statement;
use App\Models\Transaction;
use Illuminate\Support\Carbon;

/**
 * Ekran Kontrole: sve što je palo ili nedostaje, s razlogom i linkom gdje se rješava.
 * Ništa se ovdje ne popravlja automatski; svaka stavka vodi na mjesto gdje čovjek odlučuje.
 */
class ControlsService
{
    public function __construct(private readonly Settings $settings) {}

    /**
     * @return array{items: list<ControlItem>, info: array<string, mixed>}
     */
    public function collect(Organization $organization, Carbon $today): array
    {
        $orgId = $organization->id;
        $items = [];

        // 1. Izvodi na provjeri
        $review = Statement::with('bankAccount')->whereHas('bankAccount', fn ($q) => $q->where('organization_id', $orgId))->where('status', Statement::STATUS_NEEDS_REVIEW)->orderBy('statement_date')->get();
        foreach ($review as $s) {
            $items[] = new ControlItem('statement_review', 'bad', 'Izvod na provjeri', sprintf('%s br. %s (%s): %s', $s->bankAccount->name, $s->statement_number, $s->statement_date->format('d.m.Y'), collect($s->failedControls())->pluck('message')->join(' ')), route('banking.statement', $s), 'Pregledaj i prihvati uz razlog');
        }

        // 2. Izvodi koji kasne ili nedostaju
        $maxAge = (int) $this->settings->get(Settings::STATEMENT_MAX_AGE_DAYS, $orgId);
        $accounts = BankAccount::with(['statements' => fn ($q) => $q->where('status', Statement::STATUS_ACCEPTED)->orderByDesc('statement_date')->limit(1)])->where('organization_id', $orgId)->where('is_active', true)->get();
        foreach ($accounts as $a) {
            $last = $a->statements->first();
            $limit = max($maxAge, (int) $a->expected_statement_interval_days);
            if (! $last) {
                $items[] = new ControlItem('statement_missing', 'bad', 'Nema izvoda', sprintf('Račun %s nema nijedan prihvaćen izvod; plan ne može potvrditi saldo.', $a->name), route('banking.index'), 'Uvezi izvod');
            } elseif (($age = (int) $last->statement_date->diffInDays($today)) > $limit) {
                $items[] = new ControlItem('statement_stale', 'warn', 'Izvod kasni', sprintf('Račun %s: posljednji izvod %s (%d dana), dozvoljeno %d.', $a->name, $last->statement_date->format('d.m.Y'), $age, $limit), route('banking.account', $a), 'Uvezi novije izvode');
            }
        }

        // 3. Transakcije bez protivvrijednosti u KM
        $noBam = Transaction::where('organization_id', $orgId)->whereNull('amount_bam')->where('amount', '!=', 0)->count();
        if ($noBam > 0) {
            $items[] = new ControlItem('fx_missing', 'warn', 'Nedostaje kurs', sprintf('%d transakcija nema protivvrijednost u KM (nema kursa za taj dan). Zbirovi ih preskaču i broje odvojeno.', $noBam), route('banking.index'), 'Unesi kurs ili uvezi izvod s protivvrijednošću');
        }

        // 4. Neuparene i predložene transakcije
        $open = Transaction::where('organization_id', $orgId)->where('kind', 'external')->selectRaw('match_status, count(*) as c')->groupBy('match_status')->pluck('c', 'match_status');
        if (($open[PaymentMatcher::STATUS_SUGGESTED] ?? 0) > 0) {
            $items[] = new ControlItem('match_suggested', 'warn', 'Prijedlozi uparivanja', sprintf('%d transakcija ima prijedlog fakture koji čeka potvrdu.', $open[PaymentMatcher::STATUS_SUGGESTED]), route('banking.reconciliation', ['status' => 'suggested']), 'Potvrdi ili odbij');
        }
        if (($open[PaymentMatcher::STATUS_UNMATCHED] ?? 0) > 0) {
            $items[] = new ControlItem('match_unmatched', 'info', 'Neuparene transakcije', sprintf('%d eksternih transakcija bez kandidata (nepoznat partner ili nema broja fakture).', $open[PaymentMatcher::STATUS_UNMATCHED]), route('banking.reconciliation', ['status' => 'unmatched']), 'Upari ručno ili zanemari');
        }

        // 5. Mogući duplikati dokumenata
        $dups = Document::with('partner')->where('organization_id', $orgId)->whereNotNull('possible_duplicate_of')->whereNotIn('status', [Document::STATUS_DUPLICATE, Document::STATUS_REJECTED])->get();
        foreach ($dups as $d) {
            $items[] = new ControlItem('document_duplicate', 'bad', 'Mogući duplikat', sprintf('Dokument #%d (%s, %s) liči na #%d.', $d->id, $d->partner?->name ?? 'nepoznat partner', $d->number ?? 'bez broja', $d->possible_duplicate_of), route('documents.show', $d), 'Uporedi i odluči');
        }

        // 6. Obaveze: neslaganje zbira, bez roka, dospjele, čekaju odobrenje predugo
        $mismatch = Invoice::where('organization_id', $orgId)->whereNotNull('sum_mismatch_note')->where('sum_mismatch_note', 'not like', 'Objašnjeno:%')->whereNotIn('status', InvoiceStatus::CLOSED)->get();
        foreach ($mismatch as $i) {
            $items[] = new ControlItem('invoice_sum', 'bad', 'Zbir se ne slaže', sprintf('%s (%s): %s', $i->number, $i->partner?->name, $i->sum_mismatch_note), route('invoices.show', $i), 'Objasni razliku ili ispravi');
        }
        $noDue = Invoice::where('organization_id', $orgId)->whereNull('due_date')->whereNotIn('status', array_merge(InvoiceStatus::CLOSED, [InvoiceStatus::PAID, InvoiceStatus::RECONCILED]))->count();
        if ($noDue > 0) {
            $items[] = new ControlItem('invoice_no_due', 'warn', 'Obaveze bez roka', sprintf('%d otvorenih obaveza nema rok dospijeća; u planu stoje na današnjem danu.', $noDue), route('invoices.index', ['status' => 'open']), 'Unesi rok');
        }
        $overdue = Invoice::where('organization_id', $orgId)->whereIn('status', InvoiceStatus::OPEN_FOR_PAYMENT)->where('direction', 'payable')->whereDate('due_date', '<', $today->toDateString())->count();
        if ($overdue > 0) {
            $items[] = new ControlItem('invoice_overdue', 'warn', 'Dospjele obaveze', sprintf('%d odobrenih obaveza je prošlo rok, a nisu plaćene.', $overdue), route('plan.index'), 'Odluči u planu');
        }
        $stuck = Invoice::where('organization_id', $orgId)->where('status', InvoiceStatus::AWAITING_APPROVAL)->where('updated_at', '<', $today->copy()->subDays(3))->count();
        if ($stuck > 0) {
            $items[] = new ControlItem('invoice_stuck', 'warn', 'Odobrenje čeka', sprintf('%d obaveza čeka odobrenje duže od 3 dana.', $stuck), route('invoices.index', ['status' => InvoiceStatus::AWAITING_APPROVAL]), 'Odobri ili odbij');
        }

        // 7. Nepotvrđeni računi partnera koji se koriste na otvorenim obavezama
        $unverified = PartnerBankAccount::with('partner')->whereHas('partner', fn ($q) => $q->where('organization_id', $orgId))->where('status', 'unverified')
            ->whereHas('invoices', fn ($q) => $q->whereIn('status', array_merge(InvoiceStatus::OPEN_FOR_PAYMENT, [InvoiceStatus::VERIFIED, InvoiceStatus::AWAITING_APPROVAL])))->get();
        foreach ($unverified as $acc) {
            $items[] = new ControlItem('partner_account', 'bad', 'Nepotvrđen račun dobavljača', sprintf('%s: račun %s nije potvrđen drugim kanalom, a koristi se na otvorenoj obavezi.', $acc->partner->name, $acc->iban ?? $acc->account_number), route('invoices.index', ['q' => $acc->partner->name]), 'Potvrdi telefonom, ne mejlom');
        }

        // 8. OCR trajne greške i poslovi s greškom
        $ocrFailed = OcrJob::whereHas('document', fn ($q) => $q->where('organization_id', $orgId))->where('status', OcrJob::STATUS_PERMANENT_FAILURE)->with('document')->get();
        foreach ($ocrFailed->groupBy('document_id') as $docId => $jobs) {
            $items[] = new ControlItem('ocr_failed', 'warn', 'OCR nije uspio', sprintf('Dokument #%d: stranice %s nisu pročitane (%s).', $docId, $jobs->pluck('page_no')->join(', '), $jobs->first()->error ?? 'bez poruke'), route('documents.show', $docId), 'Unesi polja ručno ili ponovo snimi');
        }
        $awaitingOcr = Document::where('organization_id', $orgId)->where('status', Document::STATUS_RECEIVED)->whereHas('ocrJobs', fn ($q) => $q->whereIn('status', [OcrJob::STATUS_QUEUED, OcrJob::STATUS_LEASED]))->count();
        if ($awaitingOcr > 0) {
            $items[] = new ControlItem('ocr_waiting', 'info', 'Čeka OCR', sprintf('%d dokumenata čeka OCR radnika.', $awaitingOcr), route('documents.index', ['status' => Document::STATUS_RECEIVED]), 'Provjeri da OCR radnik radi');
        }
        $failedJobs = JobRun::where('status', 'failed')->orderByDesc('updated_at')->limit(10)->get();
        foreach ($failedJobs as $j) {
            $items[] = new ControlItem('job_failed', 'bad', 'Posao nije uspio', sprintf('%s (pokušaja %d): %s', $j->type, $j->attempts, \Illuminate\Support\Str::limit($j->last_error ?? 'bez poruke', 160)), null, 'Vidi log, ponovi posao');
        }

        // 9. ERP razlike i zdravlje integracija
        // 8. Naplata: prekršena obećanja i kupci preko limita
        $broken = Invoice::where('organization_id', $orgId)->where('direction', 'receivable')->whereNotIn('status', array_merge(InvoiceStatus::CLOSED, [InvoiceStatus::PAID, InvoiceStatus::RECONCILED]))->whereDate('promised_on', '<', $today->toDateString())->count();
        if ($broken > 0) {
            $items[] = new ControlItem('receivable_promise_broken', 'warn', 'Prekršeno obećanje uplate', sprintf('%d potraživanja: obećani datum uplate je prošao, a faktura je i dalje otvorena.', $broken), route('receivables.index'), 'Pozovi kupca, zabilježi novo obećanje');
        }
        foreach (app(\App\Domain\Receivables\Aging::class)->build($organization, \App\Domain\Access\Scope::all(), $today)['customers']->filter(fn ($c) => $c['over_limit']) as $c) {
            $items[] = new ControlItem('receivable_over_limit', 'warn', 'Kupac preko limita', sprintf('%s: otvoreno %s, limit %s.', $c['partner']->name, \App\Domain\Money\Money::format($c['by_currency'][$c['limit_currency']]['total'], $c['limit_currency']), \App\Domain\Money\Money::format($c['limit'], $c['limit_currency'])), route('receivables.index'), 'Zaustavi novu isporuku ili podigni limit uz razlog');
        }

        // 9. Porezi: dospijeće u 10 dana bez potvrđenog iznosa, ili iznos nepoznat
        foreach (\App\Models\TaxObligation::where('organization_id', $orgId)->whereNotIn('status', ['paid', 'refund'])->whereDate('due_on', '<=', $today->copy()->addDays(10)->toDateString())->whereDate('due_on', '>=', $today->copy()->subDays(45)->toDateString())->orderBy('due_on')->get() as $t) {
            $label = (\App\Domain\Tax\TaxCalendar::KINDS[$t->kind] ?? $t->kind).' '.($t->kind === 'profit_annual' ? $t->period_start->format('Y.') : $t->period_start->format('m/Y'));
            if ($t->amount() === null) {
                $items[] = new ControlItem('tax_unknown', 'warn', 'Porez nepoznatog iznosa', sprintf('%s dospijeva %s, a iznos nije poznat; plan ga ne vidi.', $label, $t->due_on->format('d.m.Y')), route('taxes.index'), 'Knjigovođa unosi iznos');
            } elseif ($t->confirmed_amount === null) {
                $items[] = new ControlItem('tax_unconfirmed', $t->due_on->lt($today) ? 'bad' : 'warn', 'Porez po procjeni', sprintf('%s dospijeva %s: u planu je procjena %s, prijava nije potvrđena.', $label, $t->due_on->format('d.m.Y'), \App\Domain\Money\Money::format($t->estimated_amount, 'BAM')), route('taxes.index'), 'Potvrdi iznos iz prijave');
            }
        }

        // 9b. Plate i fiksni troškovi: bez plata, bez iznosa, dospjelo a neoznačeno
        $recurring = app(\App\Domain\Treasury\RecurringCosts::class);
        if (! $recurring->hasPayroll($organization)) {
            $items[] = new ControlItem('payroll_missing', 'bad', 'Plate nisu u planu', 'Plate nisu prepoznate ni na jednom izvodu, pa je iznos koji smiješ potrošiti previsok.', route('banking.index'), 'Uvezi izvod s isplatom plata ili je označi na računu');
        } else {
            $estimate = app(\App\Domain\Treasury\PayrollFromStatements::class)->estimate($organization, $today);
            if ($estimate['payroll'] !== null && $estimate['payroll_contrib'] === null) {
                $items[] = new ControlItem('payroll_contrib_missing', 'bad', 'Doprinosi nisu u planu', 'Na izvodima su prepoznate plate, ali ne i porezi i doprinosi na plate. Iznos koji smiješ potrošiti je previsok.', route('banking.index'), 'Označi uplatu doprinosa na računu');
            }
        }
        if (($unknownCosts = $recurring->unknownCount($organization, $today)) > 0) {
            $items[] = new ControlItem('recurring_unknown', 'warn', 'Fiksni trošak bez iznosa', sprintf('Broj troškova bez iznosa: %d. Plan ih ne vidi.', $unknownCosts), route('recurring.index'), 'Unesi iznos');
        }
        $overdueCosts = \App\Models\PlanEvent::where('organization_id', $orgId)->where('source_type', \App\Models\RecurringCost::class)->whereIn('status', ['planned', 'overdue'])->whereDate('due_on', '<', $today->toDateString())->count();
        if ($overdueCosts > 0) {
            $items[] = new ControlItem('recurring_overdue', 'warn', 'Fiksni trošak dospio', sprintf('Broj dospijeća koja su prošla, a nisu označena kao plaćena: %d. Plan ih i dalje računa kao odliv.', $overdueCosts), route('recurring.index'), 'Označi plaćeno ili plati');
        }

        // 10. Zalihe: šifre bez potvrđenog mapiranja (kretanja ne ulaze u stanje), mrtva zaliha, artikli u minusu
        $unmapped = \App\Models\ItemAlias::where('organization_id', $orgId)->whereIn('status', ['pending', 'suggested'])->count();
        if ($unmapped > 0) {
            $items[] = new ControlItem('inventory_unmapped', 'warn', 'Šifre zaliha čekaju mapiranje', sprintf('%d šifri iz uvoza nije potvrđeno; njihova kretanja ne ulaze u stanje.', $unmapped), route('inventory.index'), 'Potvrdi mapiranje');
        }
        if (\App\Models\Item::where('organization_id', $orgId)->exists()) {
            $stock = app(\App\Domain\Inventory\StockPosition::class)->build($organization, $today);
            if ($stock['dead']->isNotEmpty()) {
                $items[] = new ControlItem('inventory_dead_stock', 'warn', 'Mrtva zaliha', sprintf('%d artikala bez prodaje duže od %d dana, vrijednost po nabavnoj %s.', $stock['dead']->count(), (int) config('inventory.dead_stock_days'), \App\Domain\Money\Money::format($stock['dead']->sum(fn ($r) => $r['value'] ?? '0'), 'BAM')), route('inventory.index'), 'Akcija, povrat dobavljaču ili otpis');
            }
            if ($stock['totals']['negative_items'] > 0) {
                $items[] = new ControlItem('inventory_negative', 'bad', 'Zaliha u minusu', sprintf('%d artikala ima negativno stanje: nepotpuni brojevi u izvoru ili prodaja bez prijema.', $stock['totals']['negative_items']), route('inventory.index'), 'Provjeri izvor i uvezi stanje na dan');
            }
            if ($stock['totals']['oversold_items'] > 0) {
                $items[] = new ControlItem('inventory_oversold', 'bad', 'Rezervisano više od stanja', sprintf('%d artikala ima više rezervisane robe nego što je fizički na stanju.', $stock['totals']['oversold_items']), route('inventory.index'), 'Naruči, prebaci ili javi kupcu rok');
            }
            $reservations = $stock['commitments']['reserved_info'];
            if ($reservations['unknown_status'] > 0) {
                $items[] = new ControlItem('reservation_unknown_status', 'warn', 'Narudžbe kupaca s nepoznatim statusom', sprintf('%d narudžbi: roba se vodi kao rezervisana dok se status ne razjasni.', $reservations['unknown_status']), route('inventory.index'), 'Ispravi status u izvoru i uvezi ponovo');
            }
            foreach ($reservations['sources'] as $source => $at) {
                if ($reservations['open_orders'] > 0 && $at->lt($today->copy()->subDays((int) config('inventory.reservations_max_age_days', 3)))) {
                    $items[] = new ControlItem('reservation_stale', 'warn', 'Rezervacije zastarjele', sprintf('Narudžbe kupaca iz izvora %s posljednji put uvezene %s; raspoloživo stanje možda nije tačno.', $source, $at->format('d.m.Y')), route('inventory.index'), 'Uvezi nove narudžbe');
                }
            }
        }
        $openOrders = \App\Models\PurchaseOrder::withCount('lines')->where('organization_id', $orgId)->whereIn('status', ['open', 'partially_received'])->orderBy('expected_on')->get();
        foreach ($openOrders->filter(fn ($o) => $o->expected_on !== null && $o->expected_on->toDateString() < $today->toDateString()) as $o) {
            $items[] = new ControlItem('purchase_order_overdue', 'warn', 'Roba kasni', sprintf('Narudžba %s očekivana %s, a prijem nije potpun.', $o->number, $o->expected_on->format('d.m.Y')), route('purchasing.index'), 'Evidentiraj prijem ili traži novi rok');
        }
        $withoutLines = $openOrders->where('lines_count', 0);
        if ($withoutLines->isNotEmpty()) {
            $items[] = new ControlItem('purchase_order_without_lines', 'warn', 'Narudžbe bez stavki', sprintf('%d otvorenih narudžbi (%s): roba u dolasku po artiklu nije poznata.', $withoutLines->count(), \Illuminate\Support\Str::limit($withoutLines->pluck('number')->implode(', '), 120)), route('purchasing.index'), 'Unesi ili uvezi stavke');
        }

        // 11. Kuriri: isporučeno a bez obračuna predugo, obračun bez uplate, neslaganja, pošiljke bez fakture
        if (config('courier.enabled')) {
            $alertDays = (int) config('courier.unremitted_alert_days', 14);
            $late = \App\Models\CourierShipment::where('organization_id', $orgId)->where('status', 'delivered')->whereNull('settlement_id')->whereDate('delivered_on', '<', $today->copy()->subDays($alertDays)->toDateString())->get();
            if ($late->isNotEmpty()) {
                $sum = $late->reduce(fn ($c, $s) => \App\Domain\Money\Money::add($c, (string) ($s->cod_amount ?? '0')), '0');
                $items[] = new ControlItem('courier_unremitted', 'bad', 'Isporučeno, a nedoznačeno', sprintf('%d pošiljki isporučeno prije više od %d dana bez obračuna kurira, otkup %s%s.', $late->count(), $alertDays, \App\Domain\Money\Money::format($sum, 'BAM'), $late->whereNull('cod_amount')->count() ? ' (dio bez iznosa)' : ''), route('courier.index', ['status' => 'unremitted']), 'Traži obračun od kurira');
            }
            foreach (\App\Models\CourierSettlement::where('organization_id', $orgId)->where('status', '!=', 'paid')->get() as $st) {
                if ($st->status === 'discrepancy') {
                    $items[] = new ControlItem('courier_discrepancy', 'warn', 'Obračun kurira s neslaganjem', sprintf('Obračun %s: %s', $st->number, \Illuminate\Support\Str::limit((string) $st->note, 160)), route('courier.index'), 'Provjeri s kurirom');
                } elseif ($st->settled_on->lt($today->copy()->subDays((int) config('courier.payment_days', 3) + 5))) {
                    $items[] = new ControlItem('courier_unpaid', 'warn', 'Obračun kurira bez uplate', sprintf('Obračun %s od %s, neto %s, uplata nije prepoznata na izvodu.', $st->number, $st->settled_on->format('d.m.Y'), \App\Domain\Money\Money::format($st->net_amount, $st->currency)), route('courier.index'), 'Upari uplatu ili pitaj kurira');
                }
            }
            $unmatched = \App\Models\CourierShipment::where('organization_id', $orgId)->whereNull('invoice_id')->where('match_status', '!=', 'ignored')->where('status', '!=', 'returned')->count();
            if ($unmatched > 0) {
                $items[] = new ControlItem('courier_unmatched', 'warn', 'Pošiljke bez fakture', sprintf('%d pošiljki nema izlaznu fakturu u aplikaciji; otkup se ne može zatvoriti na kupca.', $unmatched), route('courier.index', ['status' => 'unmatched']), 'Veži ručno ili označi bez fakture');
            }
        }

        // 12. ERP kasni: posljednji paket stariji od dozvoljenog; prikazuje se datum zadnjeg pouzdanog presjeka (codex test 9)
        $erpLag = (int) config('treasury.erp_max_lag_days', 2);
        foreach (\App\Models\ErpSource::where('organization_id', $orgId)->get() as $src) {
            $lastAt = $src->last_package_at ? \Illuminate\Support\Carbon::parse($src->last_package_at) : null;
            $cutoff = $src->last_reliable_cutoff ? \Illuminate\Support\Carbon::parse($src->last_reliable_cutoff)->format('d.m.Y') : 'nepoznat';
            if ($lastAt === null) {
                $items[] = new ControlItem('erp_missing', 'warn', 'ERP nije povezan', sprintf('%s nikad nije poslao paket; fakture i otvorene stavke iz ERP-a nisu u aplikaciji. Zadnji pouzdan presjek: %s.', $src->name, $cutoff), route('today'), 'Pokreni izvoz iz ERP-a');
            } elseif ((int) $lastAt->diffInDays($today) > $erpLag) {
                $items[] = new ControlItem('erp_stale', 'warn', 'ERP kasni', sprintf('%s: posljednji paket %s (%d dana), dozvoljeno %d. Zadnji pouzdan presjek: %s.', $src->name, $lastAt->format('d.m.Y H:i'), (int) $lastAt->diffInDays($today), $erpLag, $cutoff), route('today'), 'Provjeri izvoz iz ERP-a');
            }
        }

        // 13. Zaključan period se ne mijenja tiho: dokumenti i raspodjele unesene poslije zaključavanja, a s datumom u zaključanom periodu
        $latestLock = PeriodLock::where('organization_id', $orgId)->orderByDesc('period_end')->first();
        if ($latestLock) {
            $end = $latestLock->period_end->toDateString();
            $invAfter = Invoice::where('organization_id', $orgId)->whereDate('issue_date', '<=', $end)->where('created_at', '>', $latestLock->locked_at)->count();
            $stAfter = Statement::whereHas('bankAccount', fn ($q) => $q->where('organization_id', $orgId))->whereDate('statement_date', '<=', $end)->where('created_at', '>', $latestLock->locked_at)->count();
            $allocAfter = \App\Models\Allocation::whereHas('invoice', fn ($q) => $q->where('organization_id', $orgId)->whereDate('issue_date', '<=', $end))->where('created_at', '>', $latestLock->locked_at)->count();
            if ($invAfter + $stAfter + $allocAfter > 0) {
                $items[] = new ControlItem('locked_period_change', 'bad', 'Promjene u zaključanom periodu', sprintf('Period do %s zaključan %s (%s), a poslije toga uneseno: %d faktura, %d izvoda, %d raspodjela s datumom u tom periodu. Knjigovođa mora znati.', $latestLock->period_end->format('d.m.Y'), $latestLock->locked_at->format('d.m.Y'), $latestLock->source === 'erp' ? 'ERP' : 'knjigovođa', $invAfter, $stAfter, $allocAfter), route('controls.index'), 'Uskladi s knjigovođom ili storniraj');
            }
        }

        // 14. Odobrenje ili povrat koji nije (cijeli) umanjio nijednu fakturu: novac kupcu ili kompenzacija
        foreach (Invoice::with('partner')->where('organization_id', $orgId)->where('type', InvoiceType::CREDIT_NOTE)->whereNotIn('status', InvoiceStatus::CLOSED)->orderBy('issue_date')->get() as $credit) {
            $unused = OpenAmount::unusedCredit($credit);
            if (Money::cmp($unused, '0') > 0) {
                $items[] = new ControlItem('credit_unused', 'warn', 'Neraspoređeno odobrenje', sprintf('%s (%s): neraspoređeno %s. Faktura je već plaćena ili odobrenje nije vezano ni na jednu.', $credit->number, $credit->partner?->name, Money::format($unused, $credit->currency)), route('invoices.show', $credit), 'Provjeri šta se s kupcem ili dobavljačem dogovorilo');
            }
        }
        // 15. Fakture iz ERP-a koje čekaju (najčešće partner koji nije u pogledu): bez ovoga niko ne bi znao da nedostaju
        $latestErp = \App\Models\ErpRecord::whereIn('entity', ['invoice_in', 'invoice_out'])->whereIn('erp_source_id', \App\Models\ErpSource::where('organization_id', $orgId)->select('id'))->selectRaw('MAX(id)')->groupBy('erp_source_id', 'entity', 'source_id');
        $waiting = \App\Models\ErpRecord::whereIn('id', $latestErp)->where('map_status', 'pending')->orderBy('id')->get();
        if ($waiting->isNotEmpty()) {
            $items[] = new ControlItem('erp_pending', 'warn', 'Faktura iz PANTHEON-a čeka', sprintf('%d nije ušlo u aplikaciju jer nedostaje partner, broj ili iznos: %s.', $waiting->count(), $waiting->take(5)->map(fn ($r) => $r->payload['number'] ?? 'ID '.$r->source_id)->implode(', ').($waiting->count() > 5 ? '…' : '')), null, 'Dopuni partnera na dokumentu u PANTHEON-u');
        }
        $erp = ErpDiscrepancy::where('status', 'open')->orderByDesc('created_at')->limit(50)->get();
        foreach ($erp as $e) {
            if ($e->field === \App\Domain\Erp\MissingInErp::FIELD) {
                $gone = Invoice::with('partner')->where('organization_id', $orgId)->whereNotIn('status', InvoiceStatus::CLOSED)->find($e->subject_id);
                if ($gone) {
                    $items[] = new ControlItem('erp_deleted', 'bad', 'Fakture nema više u PANTHEON-u', sprintf('%s (%s), %s: obrisana je ili vraćena u nepotvrđeno. U aplikaciji se i dalje računa dok je ne storniraš.', $gone->number, $gone->partner?->name, Money::format($gone->gross_amount, $gone->currency)), route('invoices.show', $gone), 'Provjeri i storniraj');
                }

                continue;
            }
            $items[] = new ControlItem('erp_discrepancy', 'warn', 'Razlika prema PANTHEON-u', sprintf('%s #%s, polje %s: u aplikaciji „%s“, u ERP-u „%s“.', class_basename($e->subject_type ?? 'zapis'), $e->subject_id, $e->field, $e->app_value, $e->erp_value), $e->subject_type === Invoice::class ? route('invoices.show', $e->subject_id) : null, 'Riješi: ko je u pravu');
        }
        foreach (IntegrationHealth::where('status', '!=', 'ok')->get() as $h) {
            $items[] = new ControlItem('integration', $h->status === 'error' ? 'bad' : 'warn', 'Integracija', sprintf('%s: %s (%s)', $h->integration, $h->message ?? $h->status, $h->last_success_at ? 'posljednji uspjeh '.$h->last_success_at->format('d.m.Y H:i') : 'nikad uspješno'), route('today'), 'Provjeri konektor');
        }

        // 10. Greška prognoze (posljednje izmjerene sedmice)
        $errors = ForecastError::whereHas('snapshot', fn ($q) => $q->where('organization_id', $orgId))->orderByDesc('week_start')->limit(4)->get();
        foreach ($errors as $e) {
            $devIn = \App\Domain\Money\Money::sub($e->actual_inflow, $e->forecast_inflow);
            $devOut = \App\Domain\Money\Money::sub($e->actual_outflow, $e->forecast_outflow);
            $big = \App\Domain\Money\Money::cmp(\App\Domain\Money\Money::abs($devIn), '5000') > 0 || \App\Domain\Money\Money::cmp(\App\Domain\Money\Money::abs($devOut), '5000') > 0;
            if ($big) {
                $items[] = new ControlItem('forecast_error', 'info', 'Prognoza odstupa', sprintf('Sedmica od %s: prilivi %s prema planu %s, odlivi %s prema %s.', Carbon::parse($e->week_start)->format('d.m.'), \App\Domain\Money\Money::format($e->actual_inflow), \App\Domain\Money\Money::format($e->forecast_inflow), \App\Domain\Money\Money::format($e->actual_outflow), \App\Domain\Money\Money::format($e->forecast_outflow)), route('plan.index'), 'Provjeri pretpostavke scenarija');
            }
        }

        $snapshot = ForecastSnapshot::where('organization_id', $orgId)->orderByDesc('as_of')->first();
        $locks = PeriodLock::where('organization_id', $orgId)->orderByDesc('period_end')->limit(6)->get();

        usort($items, fn (ControlItem $a, ControlItem $b) => [$a->severityRank(), $a->title] <=> [$b->severityRank(), $b->title]);

        return [
            'items' => $items,
            'info' => [
                'last_snapshot' => $snapshot?->as_of,
                'locks' => $locks,
                'counts' => ['bad' => count(array_filter($items, fn ($i) => $i->severity === 'bad')), 'warn' => count(array_filter($items, fn ($i) => $i->severity === 'warn')), 'info' => count(array_filter($items, fn ($i) => $i->severity === 'info'))],
            ],
        ];
    }
}
