@extends('layouts.app')
@section('title', 'Kuriri')
@section('content')
    @php use App\Domain\Money\Money; use App\Models\CourierShipment; @endphp
    <div class="page-head"><h1>Kuriri</h1><span class="muted">pošiljka, otkup, dostava, obračun i uplata kao jedan lanac; isporučeno a nedoznačeno je vidljivo</span>
        <div class="actions">@include('partials.export')</div></div>

    <div class="grid grid-4">
        <div class="card stat"><div class="big-number {{ $unremittedLate ? 'error' : '' }}">{{ Money::format($unremittedAmount) }}</div><div class="muted">isporučeno, a nedoznačeno ({{ $unremittedCount }} pošiljki{{ $unremittedLate ? ', '.$unremittedLate.' duže od '.$alertDays.' d' : '' }}{{ $unremittedUnknown ? ', '.$unremittedUnknown.' bez iznosa' : '' }})</div></div>
        <div class="card stat"><div class="big-number">{{ Money::format($openNet) }}</div><div class="muted">obračunato, čeka uplatu ({{ $openSettlements->count() }} obračuna)</div></div>
        <div class="card stat"><div class="big-number {{ $unmatched ? 'error' : '' }}">{{ $unmatched }}</div><div class="muted">pošiljki bez fakture</div></div>
        <div class="card stat"><div class="big-number {{ $discrepancies ? 'error' : '' }}">{{ $discrepancies }}</div><div class="muted">neslaganja · provizija prosjek {{ $rate !== null ? Money::round(Money::mul($rate, '100'), 1).'%' : 'nepoznata (manje od 10 obračunatih)' }}</div></div>
    </div>

    @if ($canEdit)
    <section class="card">
        <div class="card-title"><h2>Uvoz</h2><span class="meta">izvoz pošiljki (portal kurira ili webshop) ili obračun kurira; CSV ili XLSX</span></div>
        <form method="POST" action="{{ route('courier.import') }}" enctype="multipart/form-data" class="grid grid-4">@csrf
            <div class="field"><label>Fajl</label><input type="file" name="file" accept=".csv,.txt,.xlsx" required></div>
            <div class="field"><label>Kurir</label><select name="courier">@foreach ($couriers as $code => $name)<option value="{{ $code }}">{{ $name }}</option>@endforeach</select></div>
            <div class="field"><label>Profil</label><select name="profile"><option value="shipments">pošiljke (broj, referenca, primalac, otkup, status, datumi)</option><option value="settlement" @selected(old('profile') === 'settlement')>obračun (broj pošiljke, naplaćeno, provizija)</option></select></div>
            <div class="field"><label>Broj obračuna (za obračun)</label><input type="text" name="settlement_number" value="{{ old('settlement_number') }}" placeholder="npr. OBR-2026-48"></div>
            <div class="field"><label>Datum obračuna</label><input type="date" name="settled_on" value="{{ old('settled_on') }}"></div>
            <div class="field"><label>Neto iz dokumenta (provjera)</label><input type="text" name="declared_net" value="{{ old('declared_net') }}" placeholder="npr. 1.234,56"></div>
            <div class="field" style="align-self:end"><button class="btn primary">Uvezi</button></div>
        </form>
        <form method="POST" action="{{ route('courier.payments') }}" style="margin-top:.5rem">@csrf<button class="btn small">Upari uplate kurira s obračunima</button> <span class="small muted">traži promet u korist u iznosu neto obračuna s imenom kurira ili brojem obračuna u opisu</span></form>
        @if ($imports->isNotEmpty())
        <div class="small muted" style="margin-top:.5rem">@foreach ($imports as $i)<div>{{ $i->created_at->format('d.m.Y H:i') }} · {{ $i->file?->original_name }} · {{ $couriers[$i->courier] ?? $i->courier }}/{{ $i->profile === 'settlement' ? 'obračun' : 'pošiljke' }} · {{ ['done' => 'novih '.$i->imported.', ažuriranih '.$i->updated.', preskočenih '.$i->skipped.', bez fakture '.$i->unmatched, 'duplicate' => 'duplikat fajla', 'failed' => 'greška: '.$i->error][$i->status] ?? $i->status }} · {{ $i->createdBy?->name }}</div>@endforeach</div>
        @endif
    </section>
    @endif

    <section class="card">
        <div class="card-title"><h2>Obračuni</h2><span class="meta">neto obračuna je potraživanje od kurira; uplata ga zatvara</span></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Obračun</th><th>Datum</th><th>Period</th><th class="num">Pošiljki</th><th class="num">Naplaćeno</th><th class="num">Provizija</th><th class="num">Neto</th><th>Uplata</th><th>Stanje</th></tr></thead>
            <tbody>@forelse ($settlements as $s)
                <tr>
                    <td class="mono">{{ $s->number }}@if ($s->invoice)<div class="small muted"><a href="{{ route('invoices.show', $s->invoice) }}">potraživanje {{ $s->invoice->number }}</a></div>@endif</td>
                    <td>{{ $s->settled_on->format('d.m.Y') }}</td>
                    <td class="small">{{ $s->period_start?->format('d.m.') }}–{{ $s->period_end?->format('d.m.Y') }}</td>
                    <td class="num">{{ $s->shipment_count }}</td>
                    <td class="num">{{ Money::format($s->collected_amount, $s->currency) }}</td>
                    <td class="num">{{ Money::format($s->commission_amount, $s->currency) }}@if (Money::cmp($s->collected_amount, '0') > 0)<div class="small muted">{{ Money::round(Money::mul(Money::div($s->commission_amount, $s->collected_amount, 6), '100'), 1) }}%</div>@endif</td>
                    <td class="num">{{ Money::format($s->net_amount, $s->currency) }}@if ($s->declared_net_amount !== null && Money::cmp($s->declared_net_amount, $s->net_amount) !== 0)<div class="small error">dokument {{ Money::format($s->declared_net_amount) }}</div>@endif</td>
                    <td class="small">{{ $s->transaction ? $s->transaction->booked_on->format('d.m.Y').' · '.Money::format($s->transaction->amount, $s->transaction->currency) : 'nije stigla' }}</td>
                    <td><span class="badge {{ ['paid' => 'ok', 'open' => 'warn', 'discrepancy' => 'bad'][$s->status] ?? '' }}">{{ ['paid' => 'plaćeno', 'open' => 'čeka uplatu', 'discrepancy' => 'neslaganje'][$s->status] ?? $s->status }}</span>@if ($s->note)<div class="small muted" style="white-space:pre-line">{{ $s->note }}</div>@endif</td>
                </tr>
            @empty<tr><td colspan="9" class="muted">Nema uvezenih obračuna.</td></tr>@endforelse</tbody>
        </table></div>
    </section>

    <section class="card">
        <div class="card-title"><h2>Pošiljke</h2><span class="meta">{{ $shipments->count() }}</span></div>
        <form method="GET" action="{{ route('courier.index') }}" class="actions-row" style="margin-bottom:.75rem">
            <input type="text" name="q" value="{{ $filters['q'] }}" placeholder="broj pošiljke, referenca, primalac">
            <select name="status"><option value="">sve</option>@foreach (['unremitted' => 'isporučeno, nedoznačeno', 'unmatched' => 'bez fakture', 'discrepancy' => 'neslaganje', 'returned' => 'vraćeno'] as $k => $l)<option value="{{ $k }}" @selected($filters['status'] === $k)>{{ $l }}</option>@endforeach</select>
            <button class="btn small">Filtriraj</button>
        </form>
        <div class="table-wrap"><table>
            <thead><tr><th>Pošiljka</th><th>Primalac · referenca</th><th>Faktura</th><th class="num">Otkup</th><th>Status</th><th>Obračun</th><th>Napomena</th></tr></thead>
            <tbody>@forelse ($shipments as $s)
                <tr>
                    <td class="mono small">{{ $s->shipment_number }}<div class="muted">{{ $s->shipped_on?->format('d.m.Y') }}</div></td>
                    <td>{{ $s->recipient_name ?? '—' }}<div class="small muted">{{ $s->reference }}</div></td>
                    <td>@if ($s->invoice)<a href="{{ route('invoices.show', $s->invoice) }}">{{ $s->invoice->number }}</a>@elseif ($s->match_status === 'ignored')<span class="muted">bez fakture</span>@elseif ($canEdit)
                        <form method="POST" action="{{ route('courier.link', $s) }}" class="decision-form">@csrf<input type="text" name="invoice_number" placeholder="broj fakture" style="width:9rem"><button class="btn small" name="action" value="link">Veži</button><button class="btn small" name="action" value="ignore">Bez fakture</button></form>
                    @else<span class="error">nema</span>@endif</td>
                    <td class="num">{{ $s->cod_amount !== null ? Money::format($s->cod_amount, $s->currency) : 'nepoznato' }}</td>
                    <td><span class="badge {{ ['delivered' => $s->settlement_id ? 'ok' : 'warn', 'returned' => 'bad', 'lost' => 'bad'][$s->status] ?? '' }}">{{ CourierShipment::STATUSES[$s->status] ?? $s->status }}</span><div class="small muted">{{ $s->delivered_on?->format('d.m.Y') ?? $s->returned_on?->format('d.m.Y') }}</div></td>
                    <td class="small">{{ $s->settlement?->number ?? ($s->status === 'delivered' ? 'nedoznačeno' : '—') }}@if ($s->settled_amount !== null)<div class="muted">{{ Money::format($s->settled_amount) }} − {{ Money::format($s->commission_amount ?? '0') }}</div>@endif</td>
                    <td class="small {{ $s->discrepancy ? 'error' : 'muted' }}">{{ $s->discrepancy ?? $s->match_note }}</td>
                </tr>
            @empty<tr><td colspan="7" class="muted">Nema pošiljki. Uvezi izvoz iz portala kurira ili webshopa.</td></tr>@endforelse</tbody>
        </table></div>
    </section>
@endsection
