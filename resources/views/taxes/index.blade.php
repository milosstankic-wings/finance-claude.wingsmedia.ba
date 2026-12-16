@extends('layouts.app')
@section('title', 'Porezi')
@section('content')
    @php use App\Domain\Money\Money; $statusLabel = ['estimated' => ['warn', 'procjena'], 'confirmed' => ['ok', 'potvrđeno'], 'refund' => ['info', 'povrat'], 'paid' => ['muted', 'plaćeno']]; @endphp
    <div class="page-head"><h1>Porezi</h1><span class="muted">kalendar s procjenom aplikacije i potvrdom knjigovođe; nepoznat iznos ostaje nepoznat</span></div>

    <section class="card">
        <div class="card-title"><h2>Obaveze</h2><span class="meta">{{ $open->count() }} otvorenih; procjena PDV-a iz faktura u aplikaciji (izlazni − ulazni), akontacija iz rješenja</span></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Porez</th><th>Period</th><th>Dospijeće</th><th class="num">Procjena</th><th>Osnova</th><th class="num">Potvrđeno</th><th>Status</th>@if ($canConfirm)<th>Odluka</th>@endif</tr></thead>
            <tbody>
            @forelse ($open as $o)
                @php $b = $o->basis ?? []; $overdue = $o->due_on->lt($today) && $o->status !== 'paid'; @endphp
                <tr class="{{ $o->amount() === null ? 'muted' : '' }}">
                    <td><strong>{{ $kinds[$o->kind] ?? $o->kind }}</strong></td>
                    <td>{{ $o->kind === 'profit_annual' ? $o->period_start->format('Y.') : $o->period_start->format('m/Y') }}</td>
                    <td class="{{ $overdue ? 'error' : '' }}">{{ $o->due_on->format('d.m.Y') }}@if ($overdue)<div class="small error">prošlo</div>@endif</td>
                    <td class="num">{{ $o->estimated_amount === null ? 'nepoznato' : Money::format($o->estimated_amount, 'BAM') }}</td>
                    <td class="small muted">
                        @if ($o->kind === 'vat' && ($b['invoices'] ?? 0) > 0)
                            izlazni {{ Money::format($b['output_tax'], 'BAM') }} − ulazni {{ Money::format($b['input_tax'], 'BAM') }} · {{ $b['invoices'] }} faktura
                            @if (($b['invoices_without_tax'] ?? 0) > 0)<div class="error">{{ $b['invoices_without_tax'] }} bez PDV polja (nije u procjeni)</div>@endif
                            @if (($b['invoices_without_fx'] ?? 0) > 0)<div class="error">{{ $b['invoices_without_fx'] }} bez kursa (nije u procjeni)</div>@endif
                        @elseif ($o->kind === 'vat')
                            nema faktura u periodu u aplikaciji; iznos iz prijave unosi knjigovođa
                        @elseif ($o->kind === 'profit_advance')
                            {{ $o->estimated_amount === null ? 'iznos akontacije nije unesen u pravila' : 'iz pravila od '.\Illuminate\Support\Carbon::parse($b['rule_valid_from'] ?? $o->period_start)->format('d.m.Y') }}
                        @else
                            {{ $b['note'] ?? '' }}
                        @endif
                    </td>
                    <td class="num">{{ $o->confirmed_amount === null ? '—' : Money::format($o->confirmed_amount, 'BAM') }}@if ($o->confirmedBy)<div class="small muted">{{ $o->confirmedBy->name }}</div>@endif</td>
                    <td><span class="badge {{ $statusLabel[$o->status][0] ?? '' }}">{{ $statusLabel[$o->status][1] ?? $o->status }}</span>@if ($o->note)<div class="small muted">{{ $o->note }}</div>@endif</td>
                    @if ($canConfirm)
                    <td>
                        <form method="POST" action="{{ route('taxes.confirm', $o) }}" class="decision-form">@csrf
                            <input type="text" name="confirmed_amount" value="{{ $o->confirmed_amount !== null ? Money::round($o->confirmed_amount) : '' }}" placeholder="iznos iz prijave (− za povrat)"><input type="text" name="note" placeholder="napomena"><button class="btn small primary">Potvrdi</button>
                        </form>
                        @if ($o->amount() !== null)
                        <form method="POST" action="{{ route('taxes.paid', $o) }}" onsubmit="return confirm('Označiti kao plaćeno?')">@csrf<button class="btn small">Plaćeno</button></form>
                        @endif
                    </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="8" class="muted">Nema otvorenih poreskih obaveza.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>

    <section class="card">
        <div class="card-title"><h2>Pravila</h2><span class="meta">stopa i rok s datumom važenja; novo pravilo ne mijenja staro</span></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Porez</th><th>Važi od</th><th class="num">Stopa</th><th class="num">Fiksni iznos</th><th>Dospijeće</th><th>Napomena</th></tr></thead>
            <tbody>@foreach ($rules as $r)
                <tr><td>{{ $kinds[$r->kind] ?? $r->kind }}</td><td>{{ $r->valid_from->format('d.m.Y') }}</td><td class="num">{{ $r->rate === null ? '—' : Money::round($r->rate, 2).' %' }}</td><td class="num">{{ $r->fixed_amount === null ? 'nepoznato' : Money::format($r->fixed_amount, 'BAM') }}</td><td>{{ $r->due_day }}. u mjesecu, {{ $r->due_month_offset }} mj. nakon perioda</td><td class="small muted">{{ $r->note }}</td></tr>
            @endforeach</tbody>
        </table></div>
        @if ($canConfirm)
        <form method="POST" action="{{ route('taxes.rule') }}" class="grid grid-4" style="margin-top:1rem">@csrf
            <div class="field"><label>Porez</label><select name="kind" required>@foreach ($kinds as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
            <div class="field"><label>Važi od</label><input type="date" name="valid_from" required value="{{ $today->copy()->startOfMonth()->toDateString() }}"></div>
            <div class="field"><label>Stopa (%)</label><input type="text" name="rate" placeholder="17"></div>
            <div class="field"><label>Fiksni iznos (KM, akontacija)</label><input type="text" name="fixed_amount" placeholder="prazno = nepoznato"></div>
            <div class="field"><label>Dan dospijeća</label><input type="number" name="due_day" value="10" min="1" max="31" required></div>
            <div class="field"><label>Mjeseci nakon perioda</label><input type="number" name="due_month_offset" value="1" min="0" max="12" required></div>
            <div class="field"><label>Razlog</label><input type="text" name="reason" placeholder="rješenje, zakon, izmjena"></div>
            <div class="field" style="align-self:end"><button class="btn primary">Zabilježi pravilo</button></div>
        </form>
        @endif
    </section>

    @if ($paid->isNotEmpty())
    <section class="card">
        <div class="card-title"><h2>Plaćeno</h2><span class="meta">posljednja plaćanja</span></div>
        <div class="table-wrap"><table><thead><tr><th>Porez</th><th>Period</th><th>Dospijeće</th><th class="num">Iznos</th><th>Napomena</th></tr></thead>
            <tbody>@foreach ($paid as $o)<tr><td>{{ $kinds[$o->kind] ?? $o->kind }}</td><td>{{ $o->period_start->format('m/Y') }}</td><td>{{ $o->due_on->format('d.m.Y') }}</td><td class="num">{{ Money::format($o->amount(), 'BAM') }}</td><td class="small muted">{{ $o->note }}</td></tr>@endforeach</tbody></table></div>
    </section>
    @endif
@endsection
