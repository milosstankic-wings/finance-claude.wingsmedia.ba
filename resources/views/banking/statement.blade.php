@extends('layouts.app')
@section('title', 'Izvod '.$statement->statement_number)
@section('content')
    @php use App\Domain\Money\Money; $c = $statement->bankAccount->currency; $sl = ['accepted' => ['ok', 'prihvaćen'], 'needs_review' => ['warn', 'na provjeri'], 'duplicate' => ['muted', 'duplikat'], 'rejected' => ['bad', 'odbijen'], 'staged' => ['muted', 'u obradi']]; @endphp
    <div class="page-head"><h1>Izvod br. {{ $statement->statement_number }}</h1><span class="badge {{ $sl[$statement->status][0] ?? '' }}">{{ $sl[$statement->status][1] ?? $statement->status }}</span>
        <span class="muted small">{{ $statement->bankAccount->name }} ({{ $c }}) · {{ $statement->statement_date->format('d.m.Y') }} · parser {{ $statement->parser }} · izvor {{ $statement->source }}</span>
        <div class="actions"><a class="btn small" href="{{ route('banking.index') }}">Nazad</a><a class="btn small" href="{{ route('banking.account', $statement->bankAccount) }}">Račun</a></div>
    </div>

    <div class="split">
        <section class="card">
            <div class="card-title"><h2>Kontrole</h2><span class="meta">jednačina stanja, zbirovi, redni broj, veza s prethodnim</span></div>
            <table><tbody>
            @foreach ($statement->control_results ?? [] as $r)
                <tr><td><span class="badge {{ $r['ok'] === true ? 'ok' : ($r['ok'] === false ? 'bad' : 'muted') }}">{{ $r['ok'] === true ? 'ok' : ($r['ok'] === false ? 'nije prošla' : 'preskočena') }}</span></td><td class="small">{{ $r['message'] }}@if ($r['ok'] === false && ($r['expected'] ?? null) !== null) <div class="muted">očekivano {{ $r['expected'] }}, nađeno {{ $r['actual'] }}</div>@endif</td></tr>
            @endforeach
            </tbody></table>
            <table style="margin-top:1rem"><tbody>
                <tr><td>Početno stanje</td><td class="num">{{ $statement->opening_balance !== null ? Money::format($statement->opening_balance, $c) : 'nepoznato' }}</td></tr>
                <tr><td>Ukupno odlivi</td><td class="num">{{ $statement->total_debit !== null ? Money::format($statement->total_debit, $c) : 'nepoznato' }}</td></tr>
                <tr><td>Ukupno prilivi</td><td class="num">{{ $statement->total_credit !== null ? Money::format($statement->total_credit, $c) : 'nepoznato' }}</td></tr>
                <tr><td><strong>Završno stanje</strong></td><td class="num"><strong>{{ $statement->closing_balance !== null ? Money::format($statement->closing_balance, $c) : 'nepoznato' }}</strong></td></tr>
                @if ($previous)<tr><td>Prethodni prihvaćeni</td><td><a href="{{ route('banking.statement', $previous) }}">br. {{ $previous->statement_number }}</a> ({{ $previous->statement_date->format('d.m.Y') }}, završno {{ Money::format($previous->closing_balance, $c) }})</td></tr>@endif
                <tr><td>Uvezao</td><td>{{ $statement->importer?->name ?? 'sistem' }} · {{ $statement->created_at->timezone('Europe/Sarajevo')->format('d.m.Y H:i') }}</td></tr>
                @if ($statement->accepted_at)<tr><td>Prihvatio</td><td>{{ $statement->acceptor?->name ?? 'automatski' }} · {{ $statement->accepted_at->timezone('Europe/Sarajevo')->format('d.m.Y H:i') }}</td></tr>@endif
            </tbody></table>
            @if ($canAccept)
            <form method="POST" action="{{ route('banking.accept', $statement) }}" style="margin-top:1rem" onsubmit="return confirm('Prihvatiti izvod iako kontrole nisu prošle?')">@csrf
                <div class="field"><label>Razlog prihvatanja bez kontrola</label><input type="text" name="reason" required minlength="5" placeholder="npr. nedostaju izvodi 9 i 10, uvezeni naknadno"></div>
                <button class="btn danger">Prihvati uz razlog</button>
            </form>
            @endif
        </section>
        <section class="card">
            <div class="card-title"><h2>Stavke</h2><span class="meta">{{ $statement->transactions->count() }}</span></div>
            <div class="table-wrap"><table>
                <thead><tr><th>Datum</th><th>Opis</th><th class="num">Iznos</th><th class="num">KM</th><th>Vrsta</th></tr></thead>
                <tbody>
                @foreach ($statement->transactions as $t)
                    <tr><td class="small">{{ $t->booked_on->format('d.m.') }}</td><td class="small">{{ $t->counterparty_name ?: $t->description }}@if ($t->counterparty_name && $t->description)<div class="muted">{{ \Illuminate\Support\Str::limit($t->description, 80) }}</div>@endif</td>
                        <td class="num {{ Money::cmp($t->amount, '0') < 0 ? 'error' : '' }}">{{ Money::format($t->amount, null) }}</td><td class="num small">{{ $t->amount_bam !== null ? Money::format($t->amount_bam, null) : '—' }}</td><td class="small">{{ $t->kind }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        </section>
    </div>
@endsection
