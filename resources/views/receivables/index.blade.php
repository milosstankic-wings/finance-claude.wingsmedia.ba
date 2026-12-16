@extends('layouts.app')
@section('title', 'Naplata')
@section('content')
    @php use App\Domain\Money\Money; use App\Domain\Receivables\Aging; $kinds = ['regular' => 'redovan', 'tender' => 'tender', 'public' => 'javni sektor', 'guarantee' => 'uz garanciju']; @endphp
    <div class="page-head"><h1>Naplata</h1><span class="muted">kupci po danima kašnjenja na {{ $today->format('d.m.Y') }}; iznosi u valuti fakture</span>
        <div class="actions">@include('partials.export')
            @foreach ($currencies as $c)<a class="btn small {{ $currency === $c ? 'primary' : '' }}" href="{{ route('receivables.index', ['currency' => $c]) }}">{{ $c }}</a>@endforeach
            @if ($currency)<a class="btn small" href="{{ route('receivables.index') }}">Sve valute</a>@endif
        </div></div>

    <section class="card">
        <div class="card-title"><h2>Starosna struktura</h2><span class="meta">otvoreno po razredima kašnjenja</span></div>
        @if ($totals === [])
            <p class="muted">Nema otvorenih potraživanja u tvom opsegu.</p>
        @else
        <div class="table-wrap"><table>
            <thead><tr><th>Valuta</th>@foreach (Aging::BUCKETS as $label)<th class="num">{{ $label }}</th>@endforeach<th class="num">Ukupno</th></tr></thead>
            <tbody>@foreach ($totals as $c => $t)
                <tr class="total"><td>{{ $c }}</td>@foreach (array_keys(Aging::BUCKETS) as $b)<td class="num {{ in_array($b, ['d61_90', 'd90p']) && Money::cmp($t[$b], '0') > 0 ? 'error' : '' }}">{{ Money::format($t[$b], $c) }}</td>@endforeach<td class="num">{{ Money::format($t['total'], $c) }}</td></tr>
            @endforeach</tbody>
        </table></div>
        @endif
    </section>

    <section class="card">
        <div class="card-title"><h2>Kupci</h2><span class="meta">{{ $customers->count() }} kupaca s otvorenim potraživanjem, najveće kašnjenje prvo</span></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Kupac</th><th>Otvoreno</th><th class="num">Najstarije</th><th>Obećano</th><th>Limit i rok</th><th>Istorija (12 mj.)</th><th>Odgovoran</th></tr></thead>
            <tbody>
            @forelse ($customers as $c)
                <tr>
                    <td><strong>{{ $c['partner']?->name ?? 'nepoznat kupac' }}</strong>@if ($c['kind'])<div class="small muted">{{ $kinds[$c['kind']] ?? $c['kind'] }}</div>@endif<div class="small muted">{{ $c['invoices'] }} {{ $c['invoices'] === 1 ? 'faktura' : 'fakture' }}</div></td>
                    <td>@foreach ($c['by_currency'] as $cur => $t)<div>{{ Money::format($t['total'], $cur) }}@if (Money::cmp(Money::add($t['d61_90'], $t['d90p']), '0') > 0) <span class="badge bad">{{ Money::format(Money::add($t['d61_90'], $t['d90p']), $cur) }} &gt;60 d</span>@endif</div>@endforeach</td>
                    <td class="num {{ $c['max_days_overdue'] > 30 ? 'error' : '' }}">{{ $c['max_days_overdue'] ? $c['max_days_overdue'].' d' : 'nedospjelo' }}</td>
                    <td>@if ($c['promised_on'])<span class="badge {{ $c['promises_broken'] ? 'bad' : 'info' }}">{{ $c['promised_on']->format('d.m.Y') }}</span>@if ($c['promises_broken'])<div class="small error">prekršeno {{ $c['promises_broken'] }}</div>@endif @else <span class="muted">—</span>@endif</td>
                    <td>
                        @if ($c['limit'] !== null)<span class="{{ $c['over_limit'] ? 'error' : '' }}">{{ Money::format($c['limit'], $c['limit_currency']) }}</span>@if ($c['over_limit'])<div class="small error">preko limita</div>@endif @else <span class="muted">bez limita</span>@endif
                        @if ($c['partner']?->payment_terms_days)<div class="small muted">rok {{ $c['partner']->payment_terms_days }} dana</div>@endif
                        @if ($canLimit && $c['partner'])
                        <details class="small"><summary>uredi</summary>
                            <form method="POST" action="{{ route('receivables.limit', $c['partner']) }}" class="decision-form">@csrf
                                <input type="text" name="credit_limit" value="{{ $c['limit'] !== null ? Money::round($c['limit']) : '' }}" placeholder="limit u {{ $c['limit_currency'] }} (prazno = bez limita)">
                                <input type="number" name="payment_terms_days" min="0" max="365" value="{{ $c['partner']->payment_terms_days }}" placeholder="rok u danima (prazno = avans)" title="Važi kad na fakturi nije upisan stvarni rok">
                                <select name="customer_kind"><option value="">vrsta kupca</option>@foreach ($kinds as $k => $l)<option value="{{ $k }}" @selected($c['kind'] === $k)>{{ $l }}</option>@endforeach</select>
                                <input type="text" name="reason" placeholder="razlog"><button class="btn small">Sačuvaj</button>
                            </form>
                        </details>
                        @endif
                    </td>
                    <td class="small">{{ $c['history']['paid'] ? $c['history']['paid'].' plaćenih, prosjek '.$c['history']['avg_days_late'].' d, najviše '.$c['history']['max_days_late'].' d' : 'nema plaćenih u 12 mj.' }}</td>
                    <td class="small">{{ $c['owner']?->name ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="muted">Nema otvorenih potraživanja.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>

    <section class="card">
        <div class="card-title"><h2>Fakture</h2><span class="meta">{{ $invoices->count() }} otvorenih; obećanje uplate po fakturi</span></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Kupac</th><th>Faktura</th><th>Dospijeće</th><th class="num">Dana</th><th class="num">Otvoreno</th><th>Status</th><th>Obećano</th></tr></thead>
            <tbody>
            @forelse ($invoices as $i)
                <tr class="{{ $i->days_overdue > 60 ? '' : ($i->days_overdue === 0 ? 'muted' : '') }}">
                    <td>{{ $i->partner?->name }}</td>
                    <td><a href="{{ route('invoices.show', $i) }}">{{ $i->number }}</a></td>
                    <td>{{ $i->due_date?->format('d.m.Y') ?? 'nepoznato' }}</td>
                    <td class="num {{ $i->days_overdue > 30 ? 'error' : '' }}">{{ $i->days_overdue ?: '—' }}</td>
                    <td class="num">{{ Money::format($i->open_amount, $i->currency) }}</td>
                    <td><span class="badge">{{ \App\Domain\Invoices\InvoiceStatus::LABELS[$i->status] ?? $i->status }}</span></td>
                    <td>
                        @if ($i->promised_on)<span class="badge {{ $i->promised_on->lt($today) ? 'bad' : 'info' }}">{{ $i->promised_on->format('d.m.Y') }}</span> <span class="small muted">{{ $i->promise_note }} · {{ $i->promisedBy?->name }}</span>@endif
                        @if ($canPromise)
                        <form method="POST" action="{{ route('receivables.promise', $i) }}" class="decision-form">@csrf
                            <input type="date" name="promised_on" value="{{ $i->promised_on?->toDateString() }}"><input type="text" name="note" value="{{ $i->promise_note }}" placeholder="ko je obećao, kako"><button class="btn small">Zabilježi</button>
                        </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="muted">Nema otvorenih faktura.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
@endsection
