@extends('layouts.app')
@section('title', 'Fiksni troškovi')
@section('content')
    @php use App\Domain\Money\Money; use App\Domain\Treasury\RecurringCosts; use App\Domain\Treasury\PayrollFromStatements; @endphp
    <div class="page-head"><h1>Fiksni troškovi</h1><span class="muted">troškove uneseš jednom, a plate se čitaju s izvoda; sve ulazi u plan i u iznos koji smiješ potrošiti</span></div>

    <div class="grid grid-3">
        <section class="card kpi"><div class="label">Mjesečno ukupno</div><div class="value">{{ Money::format($monthly['total'], 'BAM') }}</div>
            <div class="sub">@if ($hidden)bez stavki koje nemaš pravo vidjeti @endif{{ $monthly['unknown'] > 0 ? $monthly['unknown'].' bez iznosa, nije u zbiru' : '' }}{{ $monthly['missing_fx'] > 0 ? ' '.$monthly['missing_fx'].' bez kursa, nije u zbiru' : '' }}</div></section>
        @foreach (array_slice($monthly['by_kind'], 0, 2, true) as $kind => $sum)
            <section class="card kpi"><div class="label">{{ PayrollFromStatements::PARTS[$kind] ?? RecurringCosts::KINDS[$kind] ?? $kind }}</div><div class="value">{{ Money::format($sum, 'BAM') }}</div><div class="sub">mjesečno</div></section>
        @endforeach
    </div>

    @if ($suggestions->isNotEmpty())
    <section class="card">
        <div class="card-title"><h2>Prijedlozi s izvoda</h2><span class="meta">ovo plaćamo skoro svaki mjesec; ispravi šta treba i klikni „Dodaj“. Dok ne dodaš, ne ulazi u plan</span></div>
        @foreach ($suggestions as $s)
            <div class="suggestion">
                <div class="small muted">{{ $s['name'] }}{{ $s['purpose'] ? ' · '.$s['purpose'] : '' }}<br>Plaćeno: @foreach ($s['months'] as $m){{ $loop->first ? '' : ', ' }}{{ \Illuminate\Support\Carbon::parse($m['month'].'-01')->format('m/Y') }} {{ Money::format($m['amount'], null) }}@endforeach</div>
                <form method="POST" action="{{ route('recurring.store') }}" class="grid grid-4">@csrf
                    <input type="hidden" name="suggestion_key" value="{{ $s['key'] }}"><input type="hidden" name="currency" value="{{ $s['currency'] }}"><input type="hidden" name="interval_months" value="1">@if ($s['is_estimate'])<input type="hidden" name="is_estimate" value="1">@endif
                    <div class="field"><label>Naziv<input type="text" name="name" required maxlength="120" value="{{ $s['name'] }}"></label></div>
                    <div class="field"><label>Vrsta<select name="kind">@foreach ($kinds as $k => $l)<option value="{{ $k }}" @selected($s['kind'] === $k)>{{ $l }}</option>@endforeach</select></label></div>
                    <div class="field"><label>{{ $s['is_estimate'] ? 'Iznos, procjena' : 'Iznos' }} ({{ $s['currency'] === 'BAM' ? 'KM' : $s['currency'] }})<input type="text" name="amount" inputmode="decimal" required value="{{ Money::format($s['amount'], null) }}"></label></div>
                    <div class="field"><label>Sljedeće plaćanje<input type="date" name="first_due_on" required value="{{ $s['first_due_on'] }}"></label></div>
                    <div class="actions-row"><button class="btn small primary">Dodaj</button><button class="btn small" formaction="{{ route('recurring.suggestions.dismiss') }}" formnovalidate>Nije fiksni trošak</button></div>
                </form>
            </div>
        @endforeach
    </section>
    @endif

    @if ($wages !== null)
    <section class="card">
        <div class="card-title"><h2>Plate i doprinosi s izvoda</h2><span class="meta">po mjesecu isplate; naredni mjeseci su procjena po posljednjem završenom mjesecu</span></div>
        @if ($wages['months'] === [])
            <p class="muted">Na uvezenim izvodima još nije prepoznata isplata plata. Uvezi izvod, ili na ekranu <a href="{{ route('banking.index') }}">Banke</a> otvori račun i označi tu transakciju kao platu.</p>
        @else
            <p>Procjena za naredne mjesece: @foreach (PayrollFromStatements::PARTS as $part => $label)
                @php $est = $wages['estimate'][$part]; @endphp
                {{ $loop->first ? '' : '; ' }}{{ mb_strtolower($label) }} <strong>{{ $est === null ? 'nepoznato' : Money::format($est['amount'], 'BAM') }}</strong>{{ $est === null ? '' : ', oko '.$est['day'].'. u mjesecu' }}
                @endforeach</p>
            @if ($wages['estimate']['payroll'] !== null && $wages['estimate']['payroll_contrib'] === null)<div class="alert bad">Doprinosi nisu prepoznati na izvodima, pa ih plan ne vidi. Na ekranu Banke otvori račun i označi uplatu doprinosa.</div>@endif
            @if ($wages['unknown'] > 0)<div class="alert warn">Broj isplata bez protivvrijednosti u KM: {{ $wages['unknown'] }}. Nisu u zbiru.</div>@endif
            <div class="table-wrap"><table>
                <thead><tr><th>Mjesec isplate</th><th class="num">Plate</th><th class="num">Porezi i doprinosi</th><th class="num">Ukupno</th></tr></thead>
                <tbody>@foreach ($wages['months'] as $month => $m)
                    @php $n = $m['payroll']['amount'] ?? null; $p = $m['payroll_contrib']['amount'] ?? null; @endphp
                    <tr><td>{{ \Illuminate\Support\Carbon::parse($month.'-01')->format('m/Y') }}{{ $month === $today->format('Y-m') ? ' (u toku)' : '' }}</td>
                        <td class="num">{{ $n === null ? '—' : Money::format($n, 'BAM') }}</td><td class="num">{{ $p === null ? '—' : Money::format($p, 'BAM') }}</td><td class="num"><strong>{{ Money::format(Money::add($n ?? '0', $p ?? '0'), 'BAM') }}</strong></td></tr>
                @endforeach</tbody>
            </table></div>
        @endif
    </section>
    @endif

    <section class="card">
        <div class="card-title"><h2>Dospijeva u narednih 31 dan</h2><span class="meta">i sve ranije što nije označeno kao plaćeno</span></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Dospijeće</th><th>Trošak</th><th class="num">Iznos</th>@if ($canEdit)<th>Plaćanje</th>@endif</tr></thead>
            <tbody>
            @forelse ($due as $e)
                <tr><td>{{ $e->due_on->format('d.m.Y') }}@if ($e->days_overdue > 0) <span class="badge bad">kasni {{ $e->days_overdue }} d.</span>@endif</td>
                    <td>{{ $e->title }}<div class="small muted">{{ RecurringCosts::KINDS[$e->kind] ?? $e->kind }}{{ $e->certainty === 'estimated' ? ' · procjena' : '' }}</div></td>
                    <td class="num">{{ Money::format(Money::abs($e->amount), $e->currency) }}</td>
                    @if ($canEdit)
                    <td><form method="POST" action="{{ route('recurring.paid', $e) }}" class="decision-form">@csrf
                        @if (($candidates[$e->id] ?? collect())->isNotEmpty())
                            <select name="transaction_id" aria-label="Transakcija s izvoda">
                                @foreach ($candidates[$e->id] as $t)<option value="{{ $t->id }}">izvod {{ $t->booked_on->format('d.m.Y') }}: {{ \Illuminate\Support\Str::limit($t->counterparty_name ?: $t->description, 40) }}</option>@endforeach
                                <option value="">bez transakcije</option>
                            </select>
                        @endif
                        <button class="btn small">Plaćeno</button></form></td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="4" class="muted">Ništa ne dospijeva.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>

    @if ($canEdit)
    <section class="card">
        <div class="card-title"><h2>Novi trošak</h2><span class="meta">dan u mjesecu se uzima iz prvog dospijeća</span></div>
        <form method="POST" action="{{ route('recurring.store') }}" class="grid grid-4">@csrf
            <div class="field"><label for="rc-name">Naziv</label><input id="rc-name" type="text" name="name" required maxlength="120" value="{{ old('name') }}" placeholder="npr. Struja magacin"></div>
            <div class="field"><label for="rc-kind">Vrsta</label><select id="rc-kind" name="kind" required>@foreach ($kinds as $k => $l)<option value="{{ $k }}" @selected(old('kind') === $k)>{{ $l }}</option>@endforeach</select></div>
            <div class="field"><label for="rc-amount">Iznos</label><input id="rc-amount" type="text" name="amount" inputmode="decimal" value="{{ old('amount') }}" placeholder="prazno = još nepoznato"></div>
            <div class="field"><label for="rc-currency">Valuta</label><select id="rc-currency" name="currency">@foreach (RecurringCosts::CURRENCIES as $c)<option value="{{ $c }}" @selected(old('currency') === $c)>{{ $c === 'BAM' ? 'KM' : $c }}</option>@endforeach</select></div>
            <div class="field"><label for="rc-int">Koliko često</label><select id="rc-int" name="interval_months">@foreach (RecurringCosts::INTERVALS as $n => $l)<option value="{{ $n }}" @selected((int) old('interval_months') === $n)>{{ $l }}</option>@endforeach</select></div>
            <div class="field"><label for="rc-first">Prvo neplaćeno dospijeće</label><input id="rc-first" type="date" name="first_due_on" required value="{{ old('first_due_on') }}"></div>
            <div class="field"><label for="rc-partner">Dobavljač (neobavezno)</label><select id="rc-partner" name="partner_id"><option value="">bez dobavljača</option>@foreach ($partners as $p)<option value="{{ $p->id }}" @selected((int) old('partner_id') === $p->id)>{{ $p->name }}</option>@endforeach</select></div>
            <div class="field"><label for="rc-note">Napomena</label><input id="rc-note" type="text" name="note" maxlength="255" value="{{ old('note') }}"></div>
            <label class="small"><input type="checkbox" name="is_estimate" value="1" @checked(old('is_estimate'))> Iznos je procjena</label>
            <label class="small" style="grid-column:span 2"><input type="checkbox" name="arrives_as_invoice" value="1" @checked(old('arrives_as_invoice'))> Za ovo stiže faktura; kad je unesena, zamjenjuje planirani iznos za taj mjesec da se ne broji dvaput</label>
            <div class="field"><button class="btn primary">Dodaj trošak</button></div>
        </form>
    </section>
    @endif

    <section class="card">
        <div class="card-title"><h2>Svi troškovi</h2><span class="meta">{{ $active->count() }} aktivnih</span></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Trošak</th><th class="num">Iznos</th><th>Plaća se</th>@if ($canEdit)<th>Promjena</th>@endif</tr></thead>
            <tbody>
            @forelse ($active as $c)
                @php $amount = $costs->currentAmount($c, $today); $next = $c->amounts->filter(fn ($a) => $a->valid_from->gt($today) && $a->valid_from->gt($c->first_due_on))->last(); @endphp
                <tr><td><strong>{{ $c->name }}</strong><div class="small muted">{{ RecurringCosts::KINDS[$c->kind] ?? $c->kind }}{{ $c->partner ? ' · '.$c->partner->name : '' }}{{ $c->arrives_as_invoice ? ' · stiže faktura' : '' }}{{ $c->note ? ' · '.$c->note : '' }}</div></td>
                    <td class="num">@if ($amount === null)<span class="badge warn">nepoznato</span>@else{{ Money::format($amount, $c->currency) }}@endif{{ $c->is_estimate ? ' (procjena)' : '' }}
                        @if ($next)<div class="small muted">od {{ $next->valid_from->format('d.m.Y') }}: {{ $next->amount === null ? 'nepoznato' : Money::format($next->amount, $c->currency) }}</div>@endif</td>
                    <td>{{ RecurringCosts::INTERVALS[$c->interval_months] }}, {{ $c->first_due_on->day }}. u mjesecu<div class="small muted">od {{ $c->first_due_on->format('d.m.Y') }}{{ $c->ends_on ? ' do '.$c->ends_on->format('d.m.Y') : '' }}</div></td>
                    @if ($canEdit)
                    <td><details><summary class="small">Promijeni iznos ili završi</summary>
                        <form method="POST" action="{{ route('recurring.amount', $c) }}" class="decision-form">@csrf
                            <input type="text" name="amount" inputmode="decimal" required placeholder="novi iznos" aria-label="Novi iznos"><label class="small">važi od <input type="date" name="valid_from" required value="{{ $today->toDateString() }}"></label><input type="text" name="reason" placeholder="razlog" aria-label="Razlog"><button class="btn small primary">Sačuvaj iznos</button></form>
                        <form method="POST" action="{{ route('recurring.end', $c) }}" class="decision-form" style="margin-top:.5rem">@csrf
                            <label class="small">posljednji dan <input type="date" name="ends_on" required value="{{ $today->toDateString() }}"></label><button class="btn small">Završi trošak</button></form>
                    </details></td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="4" class="muted">Još nema unesenih troškova. Dok nisu uneseni, plan ih ne vidi.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        @if ($canEdit)<p class="small muted">Ako se promijeni dan plaćanja, završi stari trošak i dodaj novi.</p>@endif
    </section>

    @if ($covered->isNotEmpty())
    <section class="card"><div class="card-title"><h2>Zamijenjeno fakturom</h2></div>
        <ul class="small">@foreach ($covered as $e)<li>{{ $e->title }}, {{ $e->due_on->format('d.m.Y') }}: {{ $e->note }}</li>@endforeach</ul></section>
    @endif

    @if ($paid->isNotEmpty())
    <section class="card"><div class="card-title"><h2>Plaćeno</h2><span class="meta">posljednjih 15</span></div>
        <div class="table-wrap"><table><tbody>@foreach ($paid as $e)
            <tr><td>{{ $e->due_on->format('d.m.Y') }}</td><td>{{ $e->title }}<div class="small muted">{{ $e->realized_transaction_id ? 'vezano za izvod' : 'označeno ručno' }}</div></td><td class="num">{{ Money::format(Money::abs($e->amount), $e->currency) }}</td>
                @if ($canEdit)<td><form method="POST" action="{{ route('recurring.undo', $e) }}">@csrf<button class="btn small">Vrati u plan</button></form></td>@endif</tr>
        @endforeach</tbody></table></div></section>
    @endif

    @if ($ended->isNotEmpty())
    <section class="card"><div class="card-title"><h2>Završeni troškovi</h2></div>
        <ul class="small">@foreach ($ended as $c)<li>{{ $c->name }}, do {{ $c->ends_on->format('d.m.Y') }}</li>@endforeach</ul></section>
    @endif
@endsection
