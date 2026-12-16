@extends('layouts.app')
@section('title', 'Danas')
@section('content')
    <div class="page-head"><h1>Danas</h1><span class="muted">{{ now()->timezone('Europe/Sarajevo')->format('d.m.Y') }}</span></div>

    <section class="card">
        <div class="card-title"><h2>Izvori podataka</h2><span class="meta">datum posljednjeg izvoda po računu</span></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Banka</th><th>Račun</th><th>Valuta</th><th>Posljednji izvod</th><th>Status</th></tr></thead>
            <tbody>
            @foreach ($accounts as $a)
                @php $last = $a->statements->first(); $age = $last ? $last->statement_date->diffInDays(now()) : null; @endphp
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
