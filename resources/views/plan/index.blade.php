@extends('layouts.app')
@section('title', 'Plan novca')
@section('content')
    @php use App\Domain\Money\Money; $fmt = fn ($v) => $v === null ? 'nepoznato' : Money::format($v); $d = fn ($s) => $s ? \Illuminate\Support\Carbon::parse($s)->format('d.m.') : '—'; @endphp
    <div class="page-head"><h1>Plan novca</h1><span class="muted">{{ $today->format('d.m.Y') }} · horizont {{ $spend->forecast?->horizonDays ?? 91 }} dana</span>
        <form method="GET" class="actions"><select name="scenario" onchange="this.form.submit()">@foreach ($scenarios as $s)<option value="{{ $s->code }}" @selected($s->id === $scenario->id)>{{ $s->name }}</option>@endforeach</select></form>
    </div>

    @include('plan.partials.spend', ['spend' => $spend])

    <section class="card">
        <div class="card-title"><h2>Red odluka</h2><span class="meta">dospjelo i do 3 dana · budžet za stavke {{ $fmt($budget) }}</span></div>
        @if (empty($items))
            <p class="muted">Nema obaveza za odluku danas.</p>
        @else
        <div class="table-wrap"><table>
            <thead><tr><th>Partner / stavka</th><th>Rok</th><th class="num">Preostalo</th><th>Prijedlog</th><th class="num">Stanje poslije</th><th>Obrazloženje</th>@if ($canDecide)<th>Odluka</th>@endif</tr></thead>
            <tbody>
            @foreach ($items as $it)
                @php $prop = ['pay' => ['ok', 'Plati'], 'partial' => ['warn', 'Djelimično'], 'postpone' => ['warn', 'Odgodi'], 'hold' => ['bad', 'Zadrži']][$it['proposed_decision']] ?? ['', $it['proposed_decision']]; @endphp
                <tr>
                    <td><strong>{{ $it['partner'] ?? '—' }}</strong><div class="small muted">{{ $it['title'] }}@if ($it['is_probable']) · <span class="badge warn">vjerovatno</span>@endif</div></td>
                    <td class="small {{ $it['days_late'] > 0 ? 'error' : '' }}">{{ $d($it['due_on']) }}@if ($it['days_late'] > 0)<br>kasni {{ $it['days_late'] }} d.@endif</td>
                    <td class="num">{{ Money::format($it['remaining'], $it['currency']) }}@if ($it['currency'] !== 'BAM')<div class="small muted">{{ $it['remaining_bam'] !== null ? Money::format($it['remaining_bam']) : 'kurs nepoznat' }}</div>@endif</td>
                    <td><span class="badge {{ $prop[0] }}">{{ $prop[1] }}</span>@if ($it['proposed_amount_bam'] !== null && $it['proposed_decision'] === 'partial')<div class="small">{{ Money::format($it['proposed_amount_bam']) }}</div>@endif</td>
                    <td class="num small">{{ $it['balance_after_bam'] !== null ? Money::format($it['balance_after_bam']) : '—' }}</td>
                    <td class="small">{{ $it['reason'] }}</td>
                    @if ($canDecide)
                    <td>
                        <form method="POST" action="{{ route('plan.decide', ['event' => $it['plan_event_id'], 'scenario' => $scenario->code]) }}" class="decision-form">@csrf
                            <select name="decision"><option value="pay" @selected($it['proposed_decision'] === 'pay')>Plati</option><option value="partial" @selected($it['proposed_decision'] === 'partial')>Djelimično</option><option value="postpone" @selected($it['proposed_decision'] === 'postpone')>Odgodi</option><option value="hold" @selected($it['proposed_decision'] === 'hold')>Zadrži</option></select>
                            <input type="text" name="amount" placeholder="iznos (djelimično)" inputmode="decimal" value="{{ $it['proposed_decision'] === 'partial' && $it['proposed_amount_bam'] ? Money::format($it['proposed_amount_bam'], null) : '' }}">
                            <input type="date" name="new_date" min="{{ $today->copy()->addDay()->toDateString() }}">
                            <input type="text" name="reason" placeholder="razlog">
                            <button class="btn small primary" type="submit">Zabilježi</button>
                        </form>
                    </td>
                    @endif
                </tr>
            @endforeach
            </tbody>
        </table></div>
        @endif
    </section>

    <section class="card">
        <div class="card-title"><h2>13 sedmica</h2><span class="meta">prilivi, odlivi, najniže raspoloživo u sedmici (svi računi u KM) · @include('partials.export', ['what' => 'weeks'])</span></div>
        @if (empty($weeks))
            <p class="muted">Projekcija nije dostupna: {{ implode('; ', $spend->missingInputs) ?: 'nema podataka' }}.</p>
        @else
        <div class="table-wrap"><table>
            <thead><tr><th>Sedmica</th><th class="num">Prilivi</th><th class="num">Odlivi</th><th class="num">Neto</th><th class="num">Najniže raspoloživo</th><th>Dan</th><th class="num">Kraj sedmice</th></tr></thead>
            <tbody>
            @foreach ($weeks as $w)
                @php $low = $w['lowest_available']; $cls = $low === null ? '' : (Money::cmp($low, '0') < 0 ? 'bad' : (Money::cmp($low, $spend->reserveBam) < 0 ? 'warn' : 'ok')); @endphp
                <tr class="{{ $w['complete'] ? '' : 'muted' }}">
                    <td>{{ $w['week_no'] }}. <span class="small muted">{{ $d($w['week_start']) }}–{{ $d($w['week_end']) }}</span></td>
                    <td class="num">{{ $fmt($w['inflow']) }}</td><td class="num">{{ $fmt($w['outflow']) }}</td><td class="num">{{ $fmt($w['net']) }}</td>
                    <td class="num"><span class="badge {{ $cls }}">{{ $fmt($low) }}</span></td><td class="small">{{ $d($w['lowest_date']) }}</td><td class="num">{{ $fmt($w['closing']) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
        @endif
    </section>

    <div class="split">
        <section class="card">
            <div class="card-title"><h2>Događaji u planu</h2><span class="meta">{{ $events->count() }} u narednih 91 dan · @include('partials.export', ['what' => 'events'])</span></div>
            <div class="table-wrap"><table>
                <thead><tr><th>Očekivano</th><th>Stavka</th><th class="num">Iznos</th><th>Status</th></tr></thead>
                <tbody>
                @forelse ($events as $e)
                    <tr><td class="small">{{ $e->expected_on->format('d.m.Y') }}@if ($e->days_overdue) <span class="badge bad">kasni {{ $e->days_overdue }} d.</span>@endif</td>
                        <td class="small">{{ $e->partner?->name ?? $e->title }}<div class="muted">{{ $e->kind }} · {{ $e->certainty }}{{ $e->is_probable ? ' · vjerovatno' : '' }}</div></td>
                        <td class="num {{ Money::cmp($e->amount, '0') < 0 ? 'error' : '' }}">{{ Money::format($e->amount, $e->currency) }}</td>
                        <td class="small">{{ $e->status }}</td></tr>
                @empty
                    <tr><td colspan="4" class="muted">Nema planiranih događaja.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </section>
        <section class="card">
            <div class="card-title"><h2>18 mjeseci</h2><span class="meta">samo mjeseci koje projekcija pokriva</span></div>
            @if (empty($months))<p class="muted">Nema projekcije.</p>@else
            <div class="table-wrap"><table><thead><tr><th>Mjesec</th><th class="num">Prilivi</th><th class="num">Odlivi</th><th class="num">Kraj</th></tr></thead><tbody>
            @foreach ($months as $m)
                <tr class="{{ ($m['complete'] ?? true) ? '' : 'muted' }}"><td>{{ $m['month'] ?? ($m['label'] ?? '') }}</td><td class="num">{{ $fmt($m['inflow'] ?? null) }}</td><td class="num">{{ $fmt($m['outflow'] ?? null) }}</td><td class="num">{{ $fmt($m['closing'] ?? null) }}</td></tr>
            @endforeach
            </tbody></table></div>
            <p class="small muted">Nepotpuni mjeseci su zasivljeni: projekcija ih ne pokriva do kraja, pa brojevi nisu zbir mjeseca.</p>
            @endif
        </section>
    </div>
@endsection
