@extends('layouts.app')
@section('title', 'Kontrole')
@section('content')
    @php $groups = collect($items)->groupBy('severity'); $names = ['bad' => 'Traži odluku', 'warn' => 'Upozorenja', 'info' => 'Za informaciju']; @endphp
    <div class="page-head"><h1>Kontrole</h1><span class="muted">{{ $today->format('d.m.Y') }} · šta nije prošlo, zašto i gdje se rješava</span></div>

    <div class="grid grid-3">
        <div class="card stat"><div class="big-number error">{{ $info['counts']['bad'] }}</div><div class="muted">traži odluku</div></div>
        <div class="card stat"><div class="big-number" style="color:var(--warn)">{{ $info['counts']['warn'] }}</div><div class="muted">upozorenja</div></div>
        <div class="card stat"><div class="big-number">{{ $info['last_snapshot'] ? \Illuminate\Support\Carbon::parse($info['last_snapshot'])->format('d.m.') : '—' }}</div><div class="muted">posljednji snimak plana</div></div>
    </div>

    @if (empty($items))
        <section class="card"><p class="muted">Sve kontrole prolaze. Nema izuzetaka.</p></section>
    @endif

    @foreach (['bad', 'warn', 'info'] as $sev)
        @if (($groups[$sev] ?? collect())->isNotEmpty())
        <section class="card">
            <div class="card-title"><h2>{{ $names[$sev] }}</h2><span class="meta">{{ $groups[$sev]->count() }}</span></div>
            <div class="table-wrap"><table>
                <thead><tr><th>Kontrola</th><th>Razlog</th><th>Rješava se</th></tr></thead>
                <tbody>
                @foreach ($groups[$sev] as $it)
                    <tr><td><span class="badge {{ $sev }}">{{ $it->title }}</span></td><td class="small">{{ $it->message }}</td><td class="small">@if ($it->url)<a href="{{ $it->url }}">{{ $it->action }}</a>@else {{ $it->action }} @endif</td></tr>
                @endforeach
                </tbody>
            </table></div>
        </section>
        @endif
    @endforeach

    <section class="card">
        <div class="card-title"><h2>Zatvoreni periodi</h2><span class="meta">zatvoren mjesec se ne mijenja tiho</span></div>
        @if ($info['locks']->isEmpty())
            <p class="muted small">Nijedan period još nije zatvoren. Zatvaranje radi knjigovođa, ručno ili preko PANTHEON-a.</p>
        @else
            <ul class="small">@foreach ($info['locks'] as $l)<li>{{ \Illuminate\Support\Carbon::parse($l->period_start)->format('d.m.Y') }} – {{ \Illuminate\Support\Carbon::parse($l->period_end)->format('d.m.Y') }} · {{ $l->source }}</li>@endforeach</ul>
        @endif
    </section>
@endsection
