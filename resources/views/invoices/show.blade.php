@extends('layouts.app')
@section('title', 'Obaveza '.$invoice->number)
@section('content')
    @php
        use App\Domain\Invoices\InvoiceStatus; use App\Domain\Money\Money;
        $badge = ['verified' => '', 'awaiting_approval' => 'warn', 'approved' => 'ok', 'payment_planned' => 'ok', 'partially_paid' => 'warn', 'paid' => 'ok', 'reconciled' => 'ok', 'rejected' => 'bad', 'duplicate' => 'bad', 'cancelled' => 'muted'];
        $allocLabels = ['payment' => 'Plaćanje', 'advance_applied' => 'Primijenjen avans', 'refund' => 'Povrat', 'credit_note' => 'Knjižno odobrenje', 'offset' => 'Prebijanje', 'cash' => 'Gotovina'];
        $types = ['invoice' => 'Faktura', 'proforma' => 'Predračun', 'advance_invoice' => 'Avansna faktura', 'final_invoice' => 'Konačna faktura', 'credit_note' => 'Knjižno odobrenje'];
        $cur = $invoice->currency;
    @endphp
    <div class="page-head">
        <h1>{{ $types[$invoice->type] ?? $invoice->type }} {{ $invoice->number }}</h1>
        <span class="badge {{ $badge[$invoice->status] ?? '' }}">{{ InvoiceStatus::LABELS[$invoice->status] ?? $invoice->status }}</span>
        <span class="muted small">{{ $invoice->partner?->name }} · {{ $invoice->direction === 'payable' ? 'obaveza' : 'potraživanje' }} · verzija {{ $invoice->version }}</span>
        <div class="actions"><a class="btn small" href="{{ route('invoices.index', ['direction' => $invoice->direction]) }}">Nazad</a>@if ($invoice->document) <a class="btn small" href="{{ route('documents.show', $invoice->document) }}">Dokument #{{ $invoice->document_id }}</a>@endif</div>
    </div>

    @if (! $sumsOk)<div class="alert bad">Osnovica + porez − popust + dostava ≠ ukupno. {{ $invoice->sum_mismatch_note ? 'Objašnjenje: '.$invoice->sum_mismatch_note : 'Nema objašnjenja; obaveza se ne može odobriti dok se ne objasni.' }}</div>@endif
    @if ($invoice->partnerBankAccount && $invoice->partnerBankAccount->status !== 'verified')<div class="alert warn">Račun partnera na ovoj fakturi nije potvrđen ({{ $invoice->partnerBankAccount->status }}). Promjena računa dobavljača se potvrđuje drugim kanalom, ne mejlom. <a href="{{ route('invoices.partner-accounts') }}">Računi partnera</a></div>@endif
    @if ($erpGone)<div class="alert bad">Ove fakture nema više u PANTHEON-u ili je tamo stornirana. U aplikaciji se računa dok je ne storniraš.</div>@endif
    @if ($invoice->is_probable)<div class="alert warn">Vjerovatna obaveza: ulazi u plan kao „vjerovatno“, ne kao potvrđeno.</div>@endif

    <div class="split">
        <section class="card">
            <div class="card-title"><h2>Iznosi</h2></div>
            <table><tbody>
                <tr><td>Osnovica</td><td class="num">{{ $invoice->net_amount !== null ? Money::format($invoice->net_amount, $cur) : 'nepoznato' }}</td></tr>
                <tr><td>Porez</td><td class="num">{{ $invoice->tax_amount !== null ? Money::format($invoice->tax_amount, $cur) : 'nepoznato' }}</td></tr>
                @if ($invoice->discount_amount !== null && Money::cmp($invoice->discount_amount, '0') !== 0)<tr><td>Popust</td><td class="num">−{{ Money::format($invoice->discount_amount, $cur) }}</td></tr>@endif
                @if ($invoice->shipping_amount !== null && Money::cmp($invoice->shipping_amount, '0') !== 0)<tr><td>Dostava</td><td class="num">{{ Money::format($invoice->shipping_amount, $cur) }}</td></tr>@endif
                <tr><td><strong>Ukupno</strong></td><td class="num"><strong>{{ Money::format($invoice->gross_amount, $cur) }}</strong></td></tr>
                <tr><td>Plaćeno</td><td class="num">{{ Money::format($totals['payment'] ?? '0', $cur) }}</td></tr>
                @if (Money::cmp($totals['advance_applied'] ?? '0', '0') !== 0)<tr><td>Primijenjeni avansi</td><td class="num">{{ Money::format($totals['advance_applied'], $cur) }}</td></tr>@endif
                <tr><td><strong>Otvoreno</strong></td><td class="num"><strong>{{ Money::format(\App\Domain\Invoices\OpenAmount::of($invoice), $cur) }}</strong></td></tr>
                @if ($cur !== 'BAM')<tr><td>Kurs</td><td class="num">{{ $invoice->fx_rate ?? 'nepoznat (traži odobrenje)' }}</td></tr>@endif
            </tbody></table>
            <table style="margin-top:1rem"><tbody>
                <tr><td>Datum</td><td>{{ $invoice->issue_date?->format('d.m.Y') ?? '—' }}</td></tr>
                <tr><td>Dospijeće</td><td>{{ $invoice->due_date?->format('d.m.Y') ?? 'bez roka' }}</td></tr>
                @if ($invoice->delivery_date)<tr><td>Isporuka</td><td>{{ $invoice->delivery_date->format('d.m.Y') }}</td></tr>@endif
                @if ($invoice->order_reference)<tr><td>Narudžba</td><td class="mono">{{ $invoice->order_reference }}</td></tr>@endif
                @if ($invoice->brand)<tr><td>Brend</td><td>{{ $invoice->brand }}</td></tr>@endif
                @if ($invoice->project)<tr><td>Projekat</td><td>{{ $invoice->project }}</td></tr>@endif
                @if ($invoice->relatedInvoice)<tr><td>Povezano</td><td><a href="{{ route('invoices.show', $invoice->relatedInvoice) }}">{{ $types[$invoice->relatedInvoice->type] ?? '' }} {{ $invoice->relatedInvoice->number }}</a></td></tr>@endif
                <tr><td>Unio</td><td>{{ $invoice->enteredBy?->name ?? 'sistem' }}</td></tr>
                @if ($invoice->verified_at)<tr><td>Provjerio</td><td>{{ $invoice->verifiedBy?->name }} · {{ $invoice->verified_at->timezone('Europe/Sarajevo')->format('d.m.Y H:i') }}</td></tr>@endif
                @if ($invoice->approved_at)<tr><td>Odobrio</td><td>{{ $invoice->approvedBy?->name ?? 'automatski (ispod praga)' }} · {{ $invoice->approved_at->timezone('Europe/Sarajevo')->format('d.m.Y H:i') }}</td></tr>@endif
                @if ($invoice->cancel_reason)<tr><td>Razlog storna</td><td>{{ $invoice->cancel_reason }}</td></tr>@endif
            </tbody></table>

            @if (array_filter($actions))
            <div class="card-title" style="margin-top:1rem"><h2>Radnje</h2>@if ($actions['submit'] || $actions['approve'])<span class="meta">{{ $requiresApproval ? 'traži odobrenje direktora' : 'ispod praga: odobrava se automatski' }}</span>@endif</div>
            <div class="actions-row">
                @if ($actions['verify'])<form method="POST" action="{{ route('invoices.verify', $invoice) }}">@csrf<button class="btn primary">Provjereno</button></form>@endif
                @if ($actions['submit'])<form method="POST" action="{{ route('invoices.submit', $invoice) }}">@csrf<button class="btn primary">{{ $requiresApproval ? 'Pošalji na odobrenje' : 'Odobri (ispod praga)' }}</button></form>@endif
                @if ($actions['approve'])<form method="POST" action="{{ route('invoices.approve', $invoice) }}">@csrf<button class="btn primary">Odobri</button></form>@endif
            </div>
            @if ($invoice->status === InvoiceStatus::AWAITING_APPROVAL && ! $actions['approve'] && auth()->user()->can(\App\Domain\Access\Permissions::INVOICES_APPROVE))
                <p class="small muted">Ne možeš odobriti obavezu koju si sam provjerio (četiri oka).</p>
            @endif
            @if ($actions['reject'])
            <form method="POST" action="{{ route('invoices.reject', $invoice) }}" style="margin-top:.75rem" onsubmit="return confirm('Odbiti obavezu?')">@csrf
                <div class="actions-row"><input type="text" name="reason" placeholder="razlog odbijanja" required style="max-width:320px"><button class="btn small danger">Odbij</button></div>
            </form>
            @endif
            @if ($actions['cancel'])
            <form method="POST" action="{{ route('invoices.cancel', $invoice) }}" style="margin-top:.75rem" onsubmit="return confirm('Stornirati fakturu?')">@csrf
                <div class="actions-row"><input type="text" name="reason" placeholder="razlog storna" required maxlength="200" style="max-width:320px"><button class="btn small danger">Storniraj</button></div>
                <p class="small muted">Ako je na fakturu raspoređena uplata ili povrat, raspodjela se stornira i uplata ponovo čeka povezivanje.</p>
            </form>
            @endif
            @endif
        </section>

        <section class="card">
            @if ($invoice->lines->isNotEmpty())
            <div class="card-title"><h2>Stavke</h2><span class="meta">{{ $invoice->lines_complete ? 'kompletne' : 'nepotpune: ne koriste se za profitabilnost' }}</span></div>
            <div class="table-wrap"><table><thead><tr><th>Naziv</th><th class="num">Kol.</th><th class="num">Cijena</th><th class="num">Iznos</th></tr></thead><tbody>
            @foreach ($invoice->lines as $l)<tr><td class="small">{{ $l->name }}@if ($l->sku) <span class="muted">{{ $l->sku }}</span>@endif</td><td class="num small">{{ $l->quantity !== null ? rtrim(rtrim($l->quantity, '0'), '.') : '—' }} {{ $l->unit }}</td><td class="num small">{{ $l->unit_price !== null ? Money::format($l->unit_price, null) : '—' }}</td><td class="num">{{ $l->amount !== null ? Money::format($l->amount, null) : '—' }}</td></tr>@endforeach
            </tbody></table></div>
            @else
            <div class="card-title"><h2>Stavke</h2><span class="meta">nisu unesene; zaglavlje je dovoljno za plan</span></div>
            @endif

            <div class="card-title" style="margin-top:1rem"><h2>Raspodjele</h2><span class="meta">plaćanja, avansi, povrati; storno ne briše original</span></div>
            @if ($invoice->allocations->isEmpty() && $invoice->counterAllocations->isEmpty())
                <p class="muted small">Nema raspodjela.</p>
            @else
            <div class="table-wrap"><table><thead><tr><th>Datum</th><th>Vrsta</th><th class="num">Iznos</th><th>Izvor</th></tr></thead><tbody>
            @foreach ($invoice->allocations->sortBy('created_at') as $a)
                <tr class="{{ $a->reverses_allocation_id ? 'muted' : '' }}"><td class="small">{{ $a->created_at->format('d.m.Y') }}</td><td>{{ $allocLabels[$a->type] ?? $a->type }}@if ($a->reverses_allocation_id) <span class="badge bad">storno</span>@endif</td><td class="num">{{ Money::format($a->amount, $a->currency ?? $cur) }}</td>
                    <td class="small">@if ($a->transaction) izvod {{ $a->transaction->booked_on?->format('d.m.Y') }} @elseif ($a->counterInvoice) <a href="{{ route('invoices.show', $a->counterInvoice) }}">{{ $a->counterInvoice->number }}</a> @else {{ $a->note }} @endif</td></tr>
            @endforeach
            @foreach ($invoice->counterAllocations as $a)
                <tr><td class="small">{{ $a->created_at->format('d.m.Y') }}</td><td>{{ $allocLabels[$a->type] ?? $a->type }} <span class="muted small">(na drugoj fakturi)</span></td><td class="num">{{ Money::format($a->amount, $a->currency ?? $cur) }}</td><td class="small"><a href="{{ route('invoices.show', $a->invoice) }}">{{ $a->invoice->number }}</a></td></tr>
            @endforeach
            </tbody></table></div>
            @endif

            <div class="card-title" style="margin-top:1rem"><h2>Historija statusa</h2></div>
            <ul class="small timeline">
            @foreach ($invoice->statusHistory->sortByDesc('created_at') as $h)
                <li><strong>{{ InvoiceStatus::LABELS[$h->to_status] ?? $h->to_status }}</strong> <span class="muted">{{ $h->created_at->timezone('Europe/Sarajevo')->format('d.m.Y H:i') }} · {{ $h->user?->name ?? 'sistem' }}</span>{{ $h->reason ? ' · '.$h->reason : '' }}</li>
            @endforeach
            </ul>
        </section>
    </div>
@endsection
