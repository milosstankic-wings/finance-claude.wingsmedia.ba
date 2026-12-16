@extends('layouts.app')
@section('title', 'Nabavka')
@section('content')
    @php use App\Domain\Money\Money; $f = fn ($v, $c = 'BAM') => $v === null ? 'nepoznato' : Money::format($v, $c); $q = $input?->toArray() ?? []; $d = fn ($k, $def = '') => old($k, isset($q[$k]) && is_string($q[$k]) && preg_match('/^-?\d+\.\d{4}$/', $q[$k]) && $k !== 'fx_rate' ? Money::round($q[$k], 2) : ($q[$k] ?? $def)); @endphp
    <div class="page-head"><h1>Nabavka</h1><span class="muted">simulator proforme: nabavni trošak odvojen od novca potrebnog za uvoz; narudžbe u planu dok nisu fakturisane</span></div>

    <section class="card">
        <div class="card-title"><h2>Simulator proforme</h2><span class="meta">unesi uslove iz proforme; dobijaš redovnu, smanjenu, odgođenu varijantu i „bez kupovine“</span></div>
        <form method="GET" action="{{ route('purchasing.index') }}" class="grid grid-4">
            <div class="field"><label>Valuta</label><select name="currency">@foreach (['EUR', 'USD', 'BAM'] as $c)<option @selected($d('currency', 'EUR') === $c)>{{ $c }}</option>@endforeach</select></div>
            <div class="field"><label>Količina</label><input type="number" name="quantity" min="0" value="{{ $d('quantity') }}" required></div>
            <div class="field"><label>Cijena po komadu</label><input type="text" name="unit_price" value="{{ $d('unit_price') }}" required></div>
            <div class="field"><label>Popust (%)</label><input type="text" name="discount_pct" value="{{ $d('discount_pct', '0') }}"></div>
            <div class="field"><label>Kurs prema KM (prazno = kursna lista)</label><input type="text" name="fx_rate" value="{{ $d('fx_rate') }}"></div>
            <div class="field"><label>Avans (%)</label><input type="text" name="advance_pct" value="{{ $d('advance_pct', '30') }}"></div>
            <div class="field"><label>Datum narudžbe</label><input type="date" name="order_date" value="{{ $d('order_date', $today->toDateString()) }}"></div>
            <div class="field"><label>Rok proizvodnje (dana)</label><input type="number" name="production_days" min="0" value="{{ $d('production_days', '45') }}"></div>
            <div class="field"><label>Prevoz do prijema (dana)</label><input type="number" name="transit_days" min="0" value="{{ $d('transit_days', '14') }}"></div>
            <div class="field"><label>Prevoz (KM)</label><input type="text" name="freight_bam" value="{{ $d('freight_bam', '0') }}"></div>
            <div class="field"><label>Carina (%)</label><input type="text" name="customs_duty_pct" value="{{ $d('customs_duty_pct', '0') }}"></div>
            <div class="field"><label>Špedicija (KM)</label><input type="text" name="forwarding_bam" value="{{ $d('forwarding_bam', '0') }}"></div>
            <div class="field"><label>Uvozni PDV (%)</label><input type="text" name="import_vat_pct" value="{{ $d('import_vat_pct', '17') }}"></div>
            <div class="field"><label>Povrat PDV-a za (dana)</label><input type="number" name="vat_refund_days" min="0" value="{{ $d('vat_refund_days', '60') }}"></div>
            <div class="field"><label>Kursni rizik (% slabljenja)</label><input type="text" name="fx_risk_pct" value="{{ $d('fx_risk_pct', '0') }}"></div>
            <div class="field"><label>Kamata na kredit (% god.)</label><input type="text" name="interest_pct_year" value="{{ $d('interest_pct_year', '0') }}"></div>
            <div class="field"><label>Očekivani povrati (%)</label><input type="text" name="expected_returns_pct" value="{{ $d('expected_returns_pct', '0') }}"></div>
            <div class="field"><label>MOQ</label><input type="number" name="moq" min="0" value="{{ $d('moq', '0') }}"></div>
            <div class="field"><label>Pakovanje (kom)</label><input type="number" name="pack_size" min="1" value="{{ $d('pack_size', '1') }}"></div>
            <div class="field"><label>Kraj sezone</label><input type="date" name="season_end" value="{{ $d('season_end') }}"></div>
            <div class="field"><label>Budžet za uvoz (KM)</label><input type="text" name="budget_bam" value="{{ $d('budget_bam') }}" placeholder="prazno = bez ograničenja"></div>
            <div class="field"><label>Račun isplate</label><select name="payout_account_id"><option value="">KM tekući</option>@foreach ($accounts as $a)<option value="{{ $a->id }}" @selected((string) $d('payout_account_id') === (string) $a->id)>{{ $a->name }} ({{ $a->currency }})</option>@endforeach</select></div>
            <div class="field" style="align-self:end"><button class="btn primary">Simuliraj</button></div>
        </form>
    </section>

    @if ($simulation)
    <section class="card">
        <div class="card-title"><h2>Varijante</h2><span class="meta">kurs {{ $simulation['rate'] ?? 'nepoznat' }} ({{ $simulation['rate_source'] }}) · rezerva {{ Money::format($simulation['reserve']) }} · račun {{ $simulation['account']['name'] ?? 'nema' }}</span></div>
        @foreach ($simulation['warnings'] as $w)<div class="alert warn">{{ $w }}</div>@endforeach
        <div class="table-wrap"><table>
            <thead><tr><th>Stavka</th>@foreach ($simulation['variants'] as $code => $v)<th class="num">{{ $v['label'] }}</th>@endforeach</tr></thead>
            <tbody>
                @php $rows = [
                    ['Količina', fn ($v) => $v['quantity']],
                    ['Roba ('.$input->currency.')', fn ($v) => $f($v['goods'], $v['currency'])],
                    ['Avans · ostatak', fn ($v) => $f($v['advance'], $v['currency']).' · '.$f($v['balance'], $v['currency'])],
                    ['Roba u KM', fn ($v) => $f($v['goods_bam'])],
                    ['Prevoz + carina + špedicija', fn ($v) => $v['duty_bam'] === null ? 'nepoznato' : Money::format(Money::add($v['freight_bam'], $v['duty_bam'], $v['forwarding_bam']))],
                    ['Nabavni trošak (KM, bez PDV-a)', fn ($v) => $f($v['landed_cost_bam'])],
                    ['Po komadu (KM)', fn ($v) => $f($v['unit_landed_bam'])],
                    ['Uvozni PDV (vraća se)', fn ($v) => $f($v['import_vat_bam'])],
                    ['Novac potreban za uvoz', fn ($v) => $f($v['cash_for_import_bam'])],
                    ['Kursni rizik', fn ($v) => $f($v['fx_risk_bam'])],
                    ['Očekivani povrati', fn ($v) => $f($v['expected_returns_bam'])],
                    ['Avans · ostatak · prijem · povrat PDV', fn ($v) => $v['quantity'] ? \Illuminate\Support\Carbon::parse($v['advance_date'])->format('d.m.').' · '.\Illuminate\Support\Carbon::parse($v['balance_date'])->format('d.m.').' · '.\Illuminate\Support\Carbon::parse($v['receipt_date'])->format('d.m.Y').' · '.\Illuminate\Support\Carbon::parse($v['vat_refund_date'])->format('d.m.') : '—'],
                    ['Najniže raspoloživo (datum)', fn ($v) => $v['projection']['lowest'] === null ? 'nedostupno' : Money::format($v['projection']['lowest']).' ('.\Illuminate\Support\Carbon::parse($v['projection']['lowest_date'])->format('d.m.Y').')'],
                    ['Ispod rezerve od', fn ($v) => $v['projection']['below_reserve_from'] ? \Illuminate\Support\Carbon::parse($v['projection']['below_reserve_from'])->format('d.m.Y') : 'ne'],
                    ['Potreban kredit', fn ($v) => $f($v['needed_credit'])],
                    ['Kamata na kredit (procjena)', fn ($v) => Money::format($v['interest_cost_bam'])],
                    ['Staje u budžet (kom)', fn ($v) => $v['fits_budget_quantity'] === null ? '—' : $v['fits_budget_quantity']],
                ]; @endphp
                @foreach ($rows as [$label, $fn])
                    <tr><td>{{ $label }}</td>@foreach ($simulation['variants'] as $v)<td class="num">{{ $fn($v) }}</td>@endforeach</tr>
                @endforeach
                <tr><td>Upozorenja</td>@foreach ($simulation['variants'] as $v)<td class="small error">{{ $v['season_warning'] }} {{ $v['moq_warning'] }}</td>@endforeach</tr>
            </tbody>
        </table></div>
        @if ($canEdit)
        <form method="POST" action="{{ route('purchasing.save') }}" class="grid grid-4" style="margin-top:1rem">@csrf
            @foreach ($input->toArray() as $k => $val)<input type="hidden" name="inputs[{{ $k }}]" value="{{ $val }}">@endforeach
            <div class="field"><label>Naziv simulacije</label><input type="text" name="name" required placeholder="npr. Vesna proljeće 2027"></div>
            <div class="field"><label>Dobavljač</label><select name="partner_id"><option value="">—</option>@foreach ($partners as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select></div>
            <div class="field"><label>Napravi narudžbu iz varijante</label><select name="variant"><option value="">samo sačuvaj</option>@foreach (['regular', 'reduced', 'deferred'] as $c)<option value="{{ $c }}">{{ $variants[$c] }}</option>@endforeach</select></div>
            <div class="field"><label>Broj narudžbe / brend</label><input type="text" name="order_number" placeholder="PO-2027-001"><input type="text" name="brand" placeholder="brend"></div>
            <div class="field" style="align-self:end"><button class="btn primary">Sačuvaj</button></div>
        </form>
        @endif
    </section>
    @endif

    <section class="card">
        <div class="card-title"><h2>Narudžbe</h2><span class="meta">{{ $orders->count() }}; nefakturisani dio je u planu kao vjerovatan odliv; stavke daju robu u dolasku na ekranu Zalihe</span></div>
        @if ($canEdit)<datalist id="catalog">@foreach ($catalog as $it)<option value="{{ $it->sku }}">{{ $it->name }}</option>@endforeach</datalist>@endif
        <div class="table-wrap"><table>
            <thead><tr><th>Narudžba</th><th>Dobavljač</th><th>Očekivani prijem</th><th class="num">Ukupno</th><th class="num">Fakturisano po brendu</th><th class="num">Nefakturisano</th><th class="num">Avansirano</th><th>Prijemi</th><th>Status</th>@if ($canEdit)<th>Veži / prijem</th>@endif</tr></thead>
            <tbody>
            @forelse ($orders as $o)
                <tr>
                    <td><strong>{{ $o->number }}</strong>@if ($o->brand)<div class="small muted">{{ $o->brand }}</div>@endif @if ($o->note)<div class="small muted">{{ $o->note }}</div>@endif</td>
                    <td>{{ $o->partner?->name }}</td>
                    <td>{{ $o->expected_on?->format('d.m.Y') ?? 'nepoznato' }}</td>
                    <td class="num">{{ $f($o->total_amount, $o->currency) }}</td>
                    <td class="num small">@forelse ($invoicedByBrand[$o->id] as $brand => $amt)<div>{{ $brand }}: {{ Money::format($amt, $o->currency) }}</div>@empty —@endforelse</td>
                    <td class="num">{{ $f($o->uninvoiced, $o->currency) }}</td>
                    <td class="num" title="plaćeno na vezane fakture, a roba nije primljena">{{ in_array($o->status, ['received', 'cancelled'], true) && $o->prepaid !== null && Money::isZero($o->prepaid) ? '—' : $f($o->prepaid, $o->currency) }}</td>
                    <td class="small">@forelse ($o->receipts as $r)<div>{{ $r->number }} · {{ $r->received_on?->format('d.m.Y') }} · {{ Money::format($r->total_amount, $o->currency) }}</div>@empty —@endforelse</td>
                    <td><span class="badge">{{ ['open' => 'otvorena', 'partially_received' => 'djelimično primljeno', 'received' => 'primljeno', 'cancelled' => 'otkazana'][$o->status] ?? $o->status }}</span></td>
                    @if ($canEdit)
                    <td>
                        <form method="POST" action="{{ route('purchasing.link', $o) }}" class="decision-form">@csrf
                            <select name="invoice_id" required><option value="">faktura istog partnera</option>@foreach ($openInvoices->where('partner_id', $o->partner_id) as $inv)<option value="{{ $inv->id }}">{{ $inv->number }} · {{ Money::format($inv->gross_amount, $inv->currency) }}</option>@endforeach</select>
                            <input type="text" name="amount" placeholder="iznos (prazno = cijela)"><button class="btn small">Veži</button>
                        </form>
                        @if ($o->lines->isEmpty())
                        <form method="POST" action="{{ route('purchasing.receipt', $o) }}" class="decision-form">@csrf
                            <input type="text" name="number" placeholder="broj prijema" required><input type="date" name="received_on" value="{{ $today->toDateString() }}" required><input type="text" name="total_amount" placeholder="iznos" required><button class="btn small">Prijem</button>
                        </form>
                        @else<div class="small muted">prijem se unosi po stavkama ispod</div>@endif
                    </td>
                    @endif
                </tr>
                @include('purchasing._lines')
            @empty
                <tr><td colspan="10" class="muted">Nema narudžbi.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>

    @if ($saved->isNotEmpty())
    <section class="card">
        <div class="card-title"><h2>Sačuvane simulacije</h2><span class="meta">klik vraća ulaze u simulator</span></div>
        <div class="table-wrap"><table><thead><tr><th>Naziv</th><th>Dobavljač</th><th class="num">Količina</th><th class="num">Novac za uvoz (redovna)</th><th>Narudžba</th><th>Datum</th></tr></thead>
            <tbody>@foreach ($saved as $s)
                <tr><td><a href="{{ route('purchasing.index', $s->inputs) }}">{{ $s->name }}</a></td><td>{{ $s->partner?->name ?? '—' }}</td><td class="num">{{ $s->inputs['quantity'] ?? '' }}</td><td class="num">{{ $f($s->results['variants']['regular']['cash_for_import_bam'] ?? null) }}</td><td>{{ $s->order?->number ?? '—' }}</td><td>{{ $s->created_at->format('d.m.Y') }}</td></tr>
            @endforeach</tbody></table></div>
    </section>
    @endif
@endsection
