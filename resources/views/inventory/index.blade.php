@extends('layouts.app')
@section('title', 'Zalihe')
@section('content')
    @php use App\Domain\Money\Money; $n = fn ($v) => $v === null ? 'nepoznato' : rtrim(rtrim(number_format((float) $v, 3, ',', '.'), '0'), ','); @endphp
    <div class="page-head"><h1>Zalihe</h1><span class="muted">stanje po lokaciji, starost po datumu prijema i preostaloj količini; procjena je označena</span>
        <div class="actions">@include('partials.export')</div></div>

    <div class="grid grid-4">
        <div class="card stat"><div class="big-number">{{ Money::format($totals['value']) }}</div><div class="muted">vrijednost po nabavnoj{{ $totals['value_unknown_items'] ? ', '.$totals['value_unknown_items'].' artikala bez cijene' : '' }}</div></div>
        <div class="card stat"><div class="big-number">{{ $n($totals['quantity']) }}</div><div class="muted">komada na stanju · {{ $items->count() }} artikala</div></div>
        <div class="card stat"><div class="big-number {{ $dead->count() ? 'error' : '' }}">{{ Money::format($dead->sum(fn ($r) => $r['value'] ?? '0')) }}</div><div class="muted">mrtva zaliha ({{ $dead->count() }} artikala, bez prodaje > {{ $deadDays }} d)</div></div>
        <div class="card stat"><div class="big-number {{ $unmapped ? 'error' : '' }}">{{ $unmapped }}</div><div class="muted">šifri čeka mapiranje{{ $totals['negative_items'] ? ' · '.$totals['negative_items'].' artikala u minusu' : '' }}</div></div>
    </div>

    @if ($canEdit)
    <section class="card">
        <div class="card-title"><h2>Uvoz iz fajla</h2><span class="meta">Komoran, Sync, webshop: CSV ili XLSX s kolonama šifra, količina i po mogućnosti naziv, brend, lokacija, datum, vrsta, nabavna</span></div>
        <form method="POST" action="{{ route('inventory.import') }}" enctype="multipart/form-data" class="grid grid-4">@csrf
            <div class="field"><label>Fajl</label><input type="file" name="file" accept=".csv,.txt,.xlsx" required></div>
            <div class="field"><label>Izvor</label><input type="text" name="source" value="{{ old('source', 'komoran') }}" required placeholder="komoran, sync, webshop:bts"></div>
            <div class="field"><label>Profil</label><select name="profile"><option value="movements">kretanja (svaki red je prijem/prodaja/transfer)</option><option value="snapshot">stanje na dan (razlika ulazi kao usklađenje)</option></select></div>
            <div class="field" style="align-self:end"><button class="btn primary">Uvezi</button></div>
        </form>
        @if ($imports->isNotEmpty())
        <div class="small muted" style="margin-top:.5rem">@foreach ($imports as $i)<div>{{ $i->created_at->format('d.m.Y H:i') }} · {{ $i->file?->original_name }} · {{ $i->source }}/{{ $i->profile }} · {{ ['done' => 'uvezeno '.$i->imported.', preskočeno '.$i->skipped.', nemapirano '.$i->unmapped, 'duplicate' => 'duplikat fajla', 'failed' => 'greška: '.$i->error][$i->status] ?? $i->status }} · {{ $i->createdBy?->name }}</div>@endforeach</div>
        @endif
    </section>

    @if ($queue->isNotEmpty())
    <section class="card">
        <div class="card-title"><h2>Mapiranje uz potvrdu</h2><span class="meta">{{ $queue->count() }} šifri iz izvora čeka; kretanja ulaze u stanje tek poslije potvrde</span></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Izvor · šifra</th><th>Naziv u izvoru</th><th>Prijedlog</th><th class="num">Kretanja</th><th>Odluka</th></tr></thead>
            <tbody>@foreach ($queue as $a)
                <tr>
                    <td class="mono small">{{ $a->source }} · {{ $a->external_code }}</td>
                    <td class="small">{{ $a->external_name }}@if ($a->raw['brand'] ?? null)<div class="muted">{{ $a->raw['brand'] }}</div>@endif</td>
                    <td class="small">{{ $a->suggestedItem ? $a->suggestedItem->sku.' · '.$a->suggestedItem->name : '—' }}</td>
                    <td class="num">{{ $a->movements_count }}</td>
                    <td>
                        <form method="POST" action="{{ route('inventory.map', $a) }}" class="decision-form">@csrf
                            <select name="action"><option value="existing" @selected($a->suggestedItem)>postojeći artikal</option><option value="new" @selected(! $a->suggestedItem)>novi artikal iz podataka</option><option value="ignore">zanemari</option></select>
                            <select name="item_id"><option value="">— artikal —</option>@foreach ($allItems as $it)<option value="{{ $it->id }}" @selected($a->suggested_item_id === $it->id)>{{ $it->sku }} · {{ Str::limit($it->name, 40) }}</option>@endforeach</select>
                            <input type="text" name="brand" placeholder="brend (za novi)" value="{{ $a->raw['brand'] ?? '' }}"><button class="btn small primary">Potvrdi</button>
                        </form>
                    </td>
                </tr>
            @endforeach</tbody>
        </table></div>
    </section>
    @endif
    @endif

    <section class="card">
        <div class="card-title"><h2>Starost po brendu</h2><span class="meta">komadi po danima od prijema; interni transfer ne podmlađuje robu{{ $totals['estimated_lots'] ? ' · '.$totals['estimated_lots'].' artikala s FIFO procjenom' : '' }}</span></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Brend</th><th class="num">Artikala</th>@foreach ($buckets as $label)<th class="num">{{ $label }}</th>@endforeach<th class="num">Vrijednost</th></tr></thead>
            <tbody>@forelse ($aging as $brand => $row)
                <tr><td><a href="{{ route('inventory.index', ['brand' => $brand]) }}">{{ $brand }}</a></td><td class="num">{{ $row['items'] }}</td>@foreach (array_keys($buckets) as $b)<td class="num {{ in_array($b, ['d366_730', 'd730p']) && Money::cmp($row[$b], '0') > 0 ? 'error' : '' }}">{{ $n($row[$b]) }}</td>@endforeach<td class="num">{{ Money::format($row['value']) }}</td></tr>
            @empty<tr><td colspan="9" class="muted">Nema artikala u tvom opsegu. Uvezi fajl ili zatraži dodjelu brendova.</td></tr>@endforelse</tbody>
        </table></div>
    </section>

    <section class="card">
        <div class="card-title"><h2>Artikli</h2><span class="meta">{{ $items->count() }}</span></div>
        <form method="GET" action="{{ route('inventory.index') }}" class="actions-row" style="margin-bottom:.75rem">
            <input type="text" name="q" value="{{ $filters['q'] }}" placeholder="SKU, EAN ili naziv">
            <select name="brand"><option value="">svi brendovi</option>@foreach ($brands as $b)<option @selected($filters['brand'] === $b)>{{ $b }}</option>@endforeach</select>
            <select name="location_id"><option value="">sve lokacije</option>@foreach ($locations as $l)<option value="{{ $l->id }}" @selected((string) $filters['location_id'] === (string) $l->id)>{{ $l->name }}</option>@endforeach</select>
            <button class="btn small">Filtriraj</button>
        </form>
        <div class="table-wrap"><table>
            <thead><tr><th>SKU</th><th>Naziv</th><th>Brend</th><th class="num">Stanje</th><th>Po lokaciji</th><th>Najstarije</th><th>Posljednja prodaja</th><th class="num">Dana pokrivenosti</th><th class="num">Vrijednost</th></tr></thead>
            <tbody>@forelse ($items as $r)
                <tr class="{{ $r['dead'] ? 'muted' : '' }}">
                    <td class="mono small">{{ $r['item']->sku }}@if ($r['item']->ean)<div class="muted">{{ $r['item']->ean }}</div>@endif</td>
                    <td>{{ $r['item']->name }}@if ($r['item']->variant || $r['item']->color || $r['item']->size)<div class="small muted">{{ implode(' · ', array_filter([$r['item']->variant, $r['item']->color, $r['item']->size])) }}</div>@endif</td>
                    <td>{{ $r['item']->brand ?? '—' }}</td>
                    <td class="num {{ Money::cmp($r['quantity'], '0') < 0 ? 'error' : '' }}">{{ $n($r['quantity']) }}@if ($r['estimated'])<div class="small muted">procjena</div>@endif</td>
                    <td class="small">@foreach ($r['by_location'] as $lid => $q)<div>{{ $locations->firstWhere('id', $lid)?->name }}: {{ $n($q) }}</div>@endforeach</td>
                    <td>{{ $r['oldest']?->format('d.m.Y') ?? '—' }}</td>
                    <td>{{ $r['last_sale']?->format('d.m.Y') ?? 'nikad' }}@if ($r['dead'])<div class="small error">mrtva zaliha</div>@endif @if ($r['shortage'])<div class="small error">nestašica{{ $r['lost_sales_estimate'] ? ', izgubljeno ≈ '.$n($r['lost_sales_estimate']).' kom (procjena)' : '' }}</div>@endif</td>
                    <td class="num">{{ $r['days_of_cover'] ?? '—' }}</td>
                    <td class="num">{{ $r['value'] !== null ? Money::format($r['value']) : ($r['value_partial'] ? Money::format($r['value_partial']).' + nepoznato' : 'nepoznato') }}</td>
                </tr>
            @empty<tr><td colspan="9" class="muted">Nema artikala.</td></tr>@endforelse</tbody>
        </table></div>
    </section>
@endsection
