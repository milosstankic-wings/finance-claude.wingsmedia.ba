@extends('layouts.app')
@section('title', 'Banke')
@section('content')
    @php use App\Domain\Money\Money; $f = fn ($v, $c = 'BAM') => $v === null ? 'nepoznato' : Money::format($v, $c); $sl = ['accepted' => ['ok', 'prihvaćen'], 'needs_review' => ['warn', 'na provjeri'], 'duplicate' => ['muted', 'duplikat'], 'rejected' => ['bad', 'odbijen'], 'staged' => ['muted', 'u obradi']]; @endphp
    <div class="page-head"><h1>Banke</h1><span class="muted">stanje po izvodima na {{ \Illuminate\Support\Carbon::parse($asOf)->format('d.m.Y') }}</span>@can(\App\Domain\Access\Permissions::BANK_RECONCILE)<div class="actions"><a class="btn small" href="{{ route('banking.reconciliation') }}">Uparivanje</a></div>@endcan</div>
    @include('partials.banking-tabs')

    <section class="card">
        <div class="card-title"><h2>Računi</h2><span class="meta">vlastiti novac, dug i slobodan limit; dug se računa jednom</span></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Račun</th><th>Valuta</th><th class="num">Saldo po izvodu</th><th class="num">Vlastiti novac</th><th class="num">Dug</th><th class="num">Slobodan limit</th><th class="num">Rezervacije</th><th>Izvod</th></tr></thead>
            <tbody>
            @foreach ($accounts as $row)
                @php $a = $row['account']; $p = $row['position']; $age = $p['last_statement_date'] ? (int) \Illuminate\Support\Carbon::parse($p['last_statement_date'])->diffInDays($asOf) : null; @endphp
                <tr>
                    <td><a href="{{ route('banking.account', $a) }}">{{ $a->name }}</a><div class="small muted">{{ $a->bank->name }}</div></td>
                    <td>{{ $a->currency }}</td>
                    <td class="num">{{ $f($p['book_balance'], $a->currency) }}</td>
                    <td class="num">{{ $f($p['own_funds'], $a->currency) }}</td>
                    <td class="num {{ $p['debt'] !== null && Money::cmp($p['debt'], '0') > 0 ? 'error' : '' }}">{{ $f($p['debt'], $a->currency) }}</td>
                    <td class="num">{{ $p['limit'] !== null && Money::cmp($p['limit'], '0') > 0 ? $f($p['free_overdraft'], $a->currency).' / '.$f($p['limit'], null) : '—' }}</td>
                    <td class="num">{{ Money::cmp($p['reservations'] ?? '0', '0') > 0 ? $f($p['reservations'], $a->currency) : '—' }}</td>
                    <td class="small">@if (! $p['last_statement_date'])<span class="badge bad">nema izvoda</span>@else {{ \Illuminate\Support\Carbon::parse($p['last_statement_date'])->format('d.m.Y') }} @if ($age > $a->expected_statement_interval_days + 2)<span class="badge warn">kasni {{ $age }} d.</span>@endif @endif</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
        <p class="small muted" style="margin:.5rem 0 0">Ukupan dug organizacije: <strong>{{ $f($debt['total_debt_bam']) }}</strong>{{ $debt['unavailable'] ? ' (dio nedostupan: nema izvoda ili kursa)' : '' }}@foreach ($debt['items'] as $it) · {{ $it['name'] }} {{ Money::format($it['debt'], $it['currency']) }}@endforeach</p>
    </section>

    @if ($canImport)
    <section class="card">
        <div class="card-title"><h2>Uvoz izvoda</h2><span class="meta">PDF (NLB Banja Luka, NLB Sarajevo, ASA) ili CSV iz e-bankinga; isti fajl se ne uvozi dvaput</span></div>
        <form method="POST" action="{{ route('banking.import') }}" enctype="multipart/form-data" class="actions-row">
            @csrf
            <input type="file" name="files[]" accept=".pdf,.csv,application/pdf,text/csv" multiple required>
            <select name="account_id"><option value="">račun iz izvoda (automatski)</option>@foreach ($accounts as $row)<option value="{{ $row['account']->id }}">{{ $row['account']->name }} ({{ $row['account']->currency }})</option>@endforeach</select>
            <button class="btn primary" type="submit">Uvezi</button>
        </form>
        <p class="small muted">@if (config('mail_ingest.driver') === 'none')Automatski prijem iz mejla nije uključen, pa izvode ubacuj ručno.@else Izvodi koje banka šalje mejlom stižu sami. Ovdje ubaci one koji ne dolaze mejlom.@endif</p>
    </section>
    @endif

    @if ($review->isNotEmpty())
    <section class="card">
        <div class="card-title"><h2>Izvodi na provjeri</h2><span class="meta">kontrole nisu prošle; ne ulaze u saldo dok se ne prihvate uz razlog</span></div>
        <div class="table-wrap"><table><thead><tr><th>Račun</th><th>Br.</th><th>Datum</th><th>Šta nije prošlo</th></tr></thead><tbody>
        @foreach ($review as $s)
            <tr><td>{{ $s->bankAccount->name }}</td><td><a href="{{ route('banking.statement', $s) }}">{{ $s->statement_number }}</a></td><td class="small">{{ $s->statement_date->format('d.m.Y') }}</td><td class="small">{{ collect($s->failedControls())->pluck('message')->join(' ') }}</td></tr>
        @endforeach
        </tbody></table></div>
    </section>
    @endif

    <div class="split">
        <section class="card">
            <div class="card-title"><h2>Kretanje novca</h2><span class="meta">konsolidovano u KM, bez internih prenosa i konverzija</span></div>
            <div class="table-wrap"><table>
                <thead><tr><th></th><th class="num">{{ $periods['this'] }}</th><th class="num">{{ $periods['prev'] }}</th></tr></thead>
                <tbody>
                @foreach (['inflows_external' => 'Eksterni prilivi', 'outflows_external' => 'Eksterni odlivi', 'net_external' => 'Neto', 'owner_out' => 'Prenosi vlasniku', 'owner_in' => 'Uplate vlasnika', 'management_net' => 'Upravljački neto', 'interest' => 'Kamate', 'fees' => 'Naknade', 'loan_drawdowns' => 'Povučeni kredit', 'loan_principal' => 'Otplata glavnice', 'internal_transfers' => 'Interni prenosi', 'fx_conversions' => 'Konverzije'] as $k => $label)
                    <tr class="{{ in_array($k, ['net_external', 'management_net']) ? 'total' : '' }}"><td>{{ $label }}</td><td class="num">{{ Money::format($cashflow['this'][$k]) }}</td><td class="num">{{ Money::format($cashflow['prev'][$k]) }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
            @if ($cashflow['this']['unavailable_count'] || $cashflow['this']['unclassified_count'])
                <p class="small muted">Ovaj mjesec: {{ $cashflow['this']['unavailable_count'] }} stavki bez protivvrijednosti u KM, {{ $cashflow['this']['unclassified_count'] }} neklasifikovanih.</p>
            @endif
        </section>
        <section class="card">
            <div class="card-title"><h2>Posljednji izvodi</h2></div>
            <div class="table-wrap"><table>
                <thead><tr><th>Račun</th><th>Br.</th><th>Datum</th><th class="num">Početno</th><th class="num">Završno</th><th>Status</th></tr></thead>
                <tbody>
                @forelse ($statements as $s)
                    <tr><td class="small">{{ $s->bankAccount->name }}</td><td><a href="{{ route('banking.statement', $s) }}">{{ $s->statement_number }}</a></td><td class="small">{{ $s->statement_date->format('d.m.Y') }}</td>
                        <td class="num small">{{ $f($s->opening_balance, null) }}</td><td class="num small">{{ $f($s->closing_balance, null) }}</td>
                        <td><span class="badge {{ $sl[$s->status][0] ?? '' }}">{{ $sl[$s->status][1] ?? $s->status }}</span></td></tr>
                @empty
                    <tr><td colspan="6" class="muted">Nema uvezenih izvoda.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </section>
    </div>
@endsection
