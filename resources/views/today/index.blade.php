@extends('layouts.app')
@section('title', 'Danas')
@section('content')
    @php use App\Domain\Money\Money; @endphp
    <div class="page-head"><h1>Danas</h1><span class="muted">{{ $today->format('d.m.Y') }}</span></div>

    @if ($spend)
        @include('plan.partials.spend', ['spend' => $spend])
    @endif

    @if (! empty($waiting))
    <div class="grid grid-3">
        @isset($waiting['approve'])<a class="card stat" href="{{ route('invoices.index', ['status' => 'awaiting_approval']) }}"><div class="big-number">{{ $waiting['approve'] }}</div><div class="muted">čeka tvoje odobrenje</div></a>@endisset
        @isset($waiting['verify'])<a class="card stat" href="{{ route('invoices.index', ['status' => 'received']) }}"><div class="big-number">{{ $waiting['verify'] }}</div><div class="muted">obaveza za provjeru</div></a>@endisset
        @isset($waiting['documents'])<a class="card stat" href="{{ route('documents.index', ['status' => 'recognized']) }}"><div class="big-number">{{ $waiting['documents'] }}</div><div class="muted">dokumenata u inboxu</div></a>@endisset
    </div>
    @endif

    @if (! empty($items))
    <section class="card">
        <div class="card-title"><h2>Za odluku danas</h2><span class="meta"><a href="{{ route('plan.index') }}">otvori plan</a></span></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Partner</th><th>Rok</th><th class="num">Preostalo</th><th>Prijedlog</th><th>Zašto</th></tr></thead>
            <tbody>
            @foreach (array_slice($items, 0, 8) as $it)
                @php $prop = ['pay' => ['ok', 'Plati'], 'partial' => ['warn', 'Djelimično'], 'postpone' => ['warn', 'Odgodi'], 'hold' => ['bad', 'Zadrži']][$it['proposed_decision']] ?? ['', $it['proposed_decision']]; @endphp
                <tr><td><strong>{{ $it['partner'] ?? '—' }}</strong> <span class="small muted">{{ $it['title'] }}</span></td>
                    <td class="small {{ $it['days_late'] > 0 ? 'error' : '' }}">{{ $it['due_on'] ? \Illuminate\Support\Carbon::parse($it['due_on'])->format('d.m.') : '—' }}{{ $it['days_late'] > 0 ? ' (+'.$it['days_late'].' d.)' : '' }}</td>
                    <td class="num">{{ Money::format($it['remaining'], $it['currency']) }}</td>
                    <td><span class="badge {{ $prop[0] }}">{{ $prop[1] }}</span></td><td class="small">{{ $it['reason'] }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
    </section>
    @endif

    <section class="card">
        <div class="card-title"><h2>Izvori podataka</h2><span class="meta">datum posljednjeg izvoda po računu</span></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Banka</th><th>Račun</th><th>Valuta</th><th>Posljednji izvod</th><th>Status</th></tr></thead>
            <tbody>
            @foreach ($accounts as $a)
                @php $last = $a->statements->first(); $age = $last ? (int) $last->statement_date->diffInDays(now()) : null; @endphp
                <tr>
                    <td>{{ $a->bank->name }}</td><td>{{ $a->name }}</td><td>{{ $a->currency }}</td>
                    <td>{{ $last ? $last->statement_date->format('d.m.Y').' (br. '.$last->statement_number.')' : 'nema izvoda' }}</td>
                    <td>@if (! $last)<span class="badge bad">nedostaje</span>@elseif ($age > $a->expected_statement_interval_days + 2)<span class="badge warn">kasni {{ $age }} d.</span>@else<span class="badge ok">ažuran</span>@endif</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    </section>

    <section class="card">
        <div class="card-title"><h2>Integracije</h2></div>
        @if ($health->isEmpty())
            <p class="muted">Nijedna integracija još nije radila. PANTHEON: čeka podatke iz docs/PANTHEON.md. Mejl: čeka registraciju u docs/M365.md.</p>
        @else
            <div class="table-wrap"><table>
                <thead><tr><th>Integracija</th><th>Status</th><th>Posljednji uspjeh</th><th>Poruka</th></tr></thead>
                <tbody>
                @foreach ($health as $h)
                    <tr><td>{{ $h->integration }}</td><td><span class="badge {{ ['ok' => 'ok', 'warning' => 'warn', 'error' => 'bad'][$h->status] ?? 'muted' }}">{{ $h->status }}</span></td>
                        <td class="small">{{ $h->last_success_at?->timezone('Europe/Sarajevo')->format('d.m.Y H:i') ?? 'nikad' }}</td><td class="small">{{ $h->message }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </section>
@endsection
