@extends('layouts.app')
@section('title', 'Pazar radnji')
@section('content')
    @php
        use App\Domain\Money\Money; use Illuminate\Support\Carbon;
        $cell = fn ($v) => $v === null || Money::isZero($v) ? '—' : Money::format($v, null);
        $weekdays = ['ned', 'pon', 'uto', 'sri', 'čet', 'pet', 'sub'];
        $t = $days['totals'];
    @endphp
    <div class="page-head"><h1>Banke</h1><span class="muted">kartice i gotovina iz radnji, kako ih je banka proknjižila{{ $lastBooked ? '; posljednji izvod s karticama '.Carbon::parse($lastBooked)->format('d.m.Y') : '' }}</span></div>
    @include('partials.banking-tabs')

    <form method="GET" class="actions-row" style="margin-bottom:1rem">
        <a class="btn small" href="{{ route('banking.takings', ['mjesec' => $month->copy()->subMonth()->format('Y-m')]) }}">Prethodni mjesec</a>
        <label>Mjesec <input type="month" name="mjesec" value="{{ $month->format('Y-m') }}" onchange="this.form.submit()"></label>
        @unless ($isCurrent)<a class="btn small" href="{{ route('banking.takings', ['mjesec' => $month->copy()->addMonth()->format('Y-m')]) }}">Sljedeći mjesec</a>@endunless
    </form>

    <div class="grid grid-3">
        <section class="card kpi"><div class="label">Kartice {{ $month->format('m/Y') }}</div><div class="value">{{ Money::format($t['cards']) }}</div><div class="sub">prije provizije banke{{ Money::isZero($t['refunds']) ? '' : '; već umanjeno za povrate kupcima '.Money::format($t['refunds']) }}</div></section>
        <section class="card kpi"><div class="label">Položena gotovina {{ $month->format('m/Y') }}</div><div class="value">{{ Money::format($t['cash']) }}</div><div class="sub">po danu pologa, ne po danu prodaje</div></section>
        <section class="card kpi"><div class="label">Provizija banke na kartice</div><div class="value">{{ Money::format($t['fee']) }}</div><div class="sub">{{ $month->format('m/Y') }}</div></section>
    </div>

    <section class="card">
        <div class="card-title"><h2>Po danu, {{ $month->format('m/Y') }}</h2><span class="meta">iznosi u KM; kartice na dan prodaje, gotovina na dan pologa</span></div>
        @if ($days['rows'] === [])
            <p class="muted">Na uvezenim izvodima nema pazara za ovaj mjesec.</p>
        @else
        <div class="table-wrap"><table>
            <thead><tr><th>Dan</th><th class="num">Kartice ukupno</th><th class="num">Položena gotovina</th>@foreach ($days['shops'] as $s)<th class="num">{{ $s['name'] }}</th>@endforeach</tr></thead>
            <tbody>
            @foreach ($days['rows'] as $date => $r)
                @php $d = Carbon::parse($date); @endphp
                <tr><td style="white-space:nowrap">{{ $d->format('d.m.') }} <span class="muted small">{{ $weekdays[$d->dayOfWeek] }}</span></td><td class="num"><strong>{{ $cell($r['cards_total']) }}</strong></td><td class="num">{{ $cell($r['cash']) }}</td>@foreach ($days['shops'] as $id => $s)<td class="num">{{ $cell($r['cards'][$id] ?? null) }}</td>@endforeach</tr>
            @endforeach
                <tr class="total"><td>Ukupno</td><td class="num">{{ $cell($t['cards']) }}</td><td class="num">{{ $cell($t['cash']) }}</td>@foreach ($days['shops'] as $s)<td class="num">{{ $cell($s['gross']) }}</td>@endforeach</tr>
            </tbody>
        </table></div>
        @endif
        <p class="small muted" style="margin:.5rem 0 0">Gotovina koja je još u kasi ovdje se ne vidi. Ovaj novac je već u stanju računa, ne dodaje se ponovo.</p>
    </section>

    @if ($year['rows'] !== [])
    <section class="card">
        <div class="card-title"><h2>Po mjesecu, {{ $month->format('Y') }}</h2><span class="meta">iznosi u KM</span></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Mjesec</th><th class="num">Kartice ukupno</th><th class="num">Položena gotovina</th><th class="num">Zajedno</th>@foreach ($year['shops'] as $s)<th class="num">{{ $s['name'] }}</th>@endforeach</tr></thead>
            <tbody>
            @foreach ($year['rows'] as $m => $r)
                <tr><td><a href="{{ route('banking.takings', ['mjesec' => $m]) }}">{{ Carbon::parse($m.'-01')->format('m/Y') }}</a></td><td class="num">{{ $cell($r['cards_total']) }}</td><td class="num">{{ $cell($r['cash']) }}</td><td class="num"><strong>{{ $cell($r['total']) }}</strong></td>@foreach ($year['shops'] as $id => $s)<td class="num">{{ $cell($r['cards'][$id] ?? null) }}</td>@endforeach</tr>
            @endforeach
                <tr class="total"><td>Ukupno</td><td class="num">{{ $cell($year['totals']['cards']) }}</td><td class="num">{{ $cell($year['totals']['cash']) }}</td><td class="num">{{ $cell($year['totals']['total']) }}</td>@foreach ($year['shops'] as $s)<td class="num">{{ $cell($s['gross']) }}</td>@endforeach</tr>
                <tr><td>Provizija banke</td><td class="num">{{ $cell($year['totals']['fee']) }}</td><td></td><td></td>@foreach ($year['shops'] as $s)<td class="num">{{ $cell($s['fee']) }}@if ($s['fee_pct'] !== null)<div class="small muted">{{ Money::format($s['fee_pct'], null, 1) }}%</div>@endif</td>@endforeach</tr>
            </tbody>
        </table></div>
    </section>
    @endif
@endsection
