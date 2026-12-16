@extends('layouts.app')
@section('title', $account->name)
@section('content')
    @php use App\Domain\Money\Money; $c = $account->currency; $f = fn ($v) => $v === null ? 'nepoznato' : Money::format($v, $c); @endphp
    <div class="page-head"><h1>{{ $account->name }}</h1><span class="muted">{{ $account->bank->name }} · {{ $c }}</span><div class="actions">@can(\App\Domain\Access\Permissions::EXPORT_SENSITIVE)@include('partials.export')@endcan<a class="btn small" href="{{ route('banking.index') }}">Nazad</a></div></div>

    <div class="grid grid-4">
        <div class="card stat"><div class="big-number">{{ $f($position['book_balance']) }}</div><div class="muted">saldo po izvodu {{ $position['last_statement_date'] ? \Illuminate\Support\Carbon::parse($position['last_statement_date'])->format('d.m.Y') : '' }}</div></div>
        <div class="card stat"><div class="big-number">{{ $f($position['own_funds']) }}</div><div class="muted">vlastiti novac</div></div>
        <div class="card stat"><div class="big-number {{ $position['debt'] !== null && Money::cmp($position['debt'], '0') > 0 ? 'error' : '' }}">{{ $f($position['debt']) }}</div><div class="muted">dug</div></div>
        <div class="card stat"><div class="big-number">{{ $position['limit'] !== null && Money::cmp($position['limit'], '0') > 0 ? $f($position['free_overdraft']) : '—' }}</div><div class="muted">slobodan limit</div></div>
    </div>

    <section class="card">
        <form method="GET" class="actions-row" style="margin-bottom:.75rem">
            <label class="small">od <input type="date" name="from" value="{{ $from }}"></label>
            <label class="small">do <input type="date" name="to" value="{{ $to }}"></label>
            <select name="kind"><option value="">sve vrste</option>@foreach ($kinds as $k)<option value="{{ $k }}" @selected($kind === $k)>{{ $k }}</option>@endforeach</select>
            <button class="btn small" type="submit">Prikaži</button>
        </form>
        <div class="table-wrap"><table>
            <thead><tr><th>Datum</th><th>Partner / opis</th><th class="num">Iznos</th><th class="num">KM</th><th>Vrsta</th><th>Izvod</th></tr></thead>
            <tbody>
            @forelse ($transactions as $t)
                <tr><td class="small">{{ $t->booked_on->format('d.m.Y') }}</td><td class="small">{{ $t->counterparty_name ?: $t->description }}@if ($t->counterparty_name && $t->description)<div class="muted">{{ \Illuminate\Support\Str::limit($t->description, 90) }}</div>@endif</td>
                    <td class="num {{ Money::cmp($t->amount, '0') < 0 ? 'error' : '' }}">{{ Money::format($t->amount, null) }}</td><td class="num small">{{ $t->amount_bam !== null ? Money::format($t->amount_bam, null) : '—' }}</td>
                    <td class="small">@if ($canSetKind && isset($manualKinds[$t->kind]) && Money::cmp($t->amount, '0') < 0 && in_array($t->match_status, ['unmatched', 'suggested'], true))
                        <form method="POST" action="{{ route('banking.kind', $t) }}" class="actions-row">@csrf<select name="kind" aria-label="Vrsta transakcije">@foreach ($manualKinds as $k => $l)<option value="{{ $k }}" @selected($t->kind === $k)>{{ $l }}</option>@endforeach</select><button class="btn small">Sačuvaj</button></form>
                        @else{{ $manualKinds[$t->kind] ?? $t->kind }}@endif @if ($t->transfer_link_id) <span class="badge muted">upareno</span>@endif</td>
                    <td class="small">@if ($t->statement)<a href="{{ route('banking.statement', $t->statement) }}">{{ $t->statement->statement_number }}</a>@endif</td></tr>
            @empty
                <tr><td colspan="6" class="muted">Nema transakcija u periodu.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $transactions->links() }}
    </section>
@endsection
