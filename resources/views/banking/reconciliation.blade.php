@extends('layouts.app')
@section('title', 'Uparivanje')
@section('content')
    @php use App\Domain\Money\Money; use App\Domain\Reconciliation\PaymentMatcher; $labels = ['unmatched' => 'bez kandidata', 'suggested' => 'prijedlog', 'partially_matched' => 'djelimično', 'matched' => 'upareno', 'ignored' => 'nije za fakturu']; $badge = ['unmatched' => 'bad', 'suggested' => 'warn', 'partially_matched' => 'warn', 'matched' => 'ok', 'ignored' => 'muted']; @endphp
    <div class="page-head"><h1>Uparivanje</h1><span class="muted">uplate i isplate prema fakturama; automatski samo uz referencu, partnera i iznos</span>
        <div class="actions"><a class="btn small" href="{{ route('banking.index') }}">Banke</a><form method="POST" action="{{ route('banking.reconciliation.run') }}">@csrf<button class="btn small primary">Pokreni automatsko uparivanje</button></form></div>
    </div>

    <section class="card">
        <div class="actions-row" style="margin-bottom:.75rem">
            <a class="btn small {{ $status === 'open' ? 'primary' : '' }}" href="{{ route('banking.reconciliation') }}">Otvoreno ({{ ($counts['unmatched'] ?? 0) + ($counts['suggested'] ?? 0) + ($counts['partially_matched'] ?? 0) }})</a>
            @foreach (['suggested', 'unmatched', 'matched', 'ignored'] as $s)
                <a class="btn small {{ $status === $s ? 'primary' : '' }}" href="{{ route('banking.reconciliation', ['status' => $s]) }}">{{ ucfirst($labels[$s]) }} ({{ $counts[$s] ?? 0 }})</a>
            @endforeach
        </div>
        @forelse ($transactions as $t)
            @php $rem = $remaining($t); $cands = $suggestions[$t->id]; @endphp
            <div class="match-row">
                <div class="match-tx">
                    <div><strong>{{ $t->counterparty_name ?: '—' }}</strong> <span class="badge {{ $badge[$t->match_status] ?? '' }}">{{ $labels[$t->match_status] ?? $t->match_status }}</span></div>
                    <div class="small muted">{{ $t->booked_on->format('d.m.Y') }} · {{ $t->bankAccount->name }}@if ($t->statement) · izvod <a href="{{ route('banking.statement', $t->statement) }}">{{ $t->statement->statement_number }}</a>@endif</div>
                    <div class="small">{{ $t->description }}@if ($t->reference) · ref. {{ $t->reference }}@endif</div>
                    <div class="small muted">{{ $t->counterparty_account }}</div>
                    <div class="num" style="text-align:left"><strong class="{{ Money::cmp($t->amount, '0') < 0 ? 'error' : '' }}">{{ Money::format($t->amount, $t->currency) }}</strong>@if (Money::cmp($rem, Money::abs($t->amount)) !== 0 && Money::cmp($rem, '0') > 0) <span class="small muted">neraspodijeljeno {{ Money::format($rem, null) }}</span>@endif</div>
                </div>
                <div class="match-cands">
                    @if ($cands->isEmpty())
                        @if (in_array($t->match_status, [PaymentMatcher::STATUS_MATCHED, PaymentMatcher::STATUS_IGNORED]))
                            <span class="small muted">{{ $t->match_status === 'matched' ? 'Raspodijeljeno.' : 'Označeno da nije za fakturu.' }}</span>
                        @else
                            <span class="small muted">Nema kandidata: nepoznat partner i nema broja fakture u opisu. Ručno: unesi broj fakture.</span>
                            <form method="POST" action="{{ route('banking.reconciliation.apply', $t) }}" class="actions-row" style="margin-top:.4rem">@csrf
                                <input type="number" name="invoice_id" placeholder="ID fakture" required style="max-width:120px"><input type="text" name="amount" inputmode="decimal" value="{{ Money::format($rem, null) }}" style="max-width:140px"><button class="btn small">Upari</button>
                            </form>
                        @endif
                    @else
                        @foreach ($cands as $c)
                            <form method="POST" action="{{ route('banking.reconciliation.apply', $t) }}" class="cand">@csrf
                                <input type="hidden" name="invoice_id" value="{{ $c->invoice->id }}">
                                <div><a href="{{ route('invoices.show', $c->invoice) }}">{{ $c->invoice->number }}</a> · {{ $c->invoice->partner?->name }} · otvoreno {{ Money::format(\App\Domain\Invoices\OpenAmount::of($c->invoice), $c->invoice->currency) }}@if ($c->isAutoEligible()) <span class="badge ok">sigurno</span>@elseif ($c->partial) <span class="badge warn">djelimično</span>@endif</div>
                                <div class="small muted">{{ implode(' · ', $c->reasons) }}</div>
                                <div class="actions-row"><input type="text" name="amount" inputmode="decimal" value="{{ Money::format($c->amount, null) }}" style="max-width:140px"><button class="btn small primary">Upari {{ Money::format($c->amount, null) }}</button></div>
                            </form>
                        @endforeach
                    @endif
                    @if (! in_array($t->match_status, [PaymentMatcher::STATUS_MATCHED, PaymentMatcher::STATUS_IGNORED]))
                        <form method="POST" action="{{ route('banking.reconciliation.ignore', $t) }}" class="actions-row" style="margin-top:.4rem">@csrf<input type="text" name="reason" placeholder="nije za fakturu: razlog" required style="max-width:260px"><button class="btn small">Zanemari</button></form>
                    @endif
                </div>
            </div>
        @empty
            <p class="muted">Nema transakcija za ovaj filter.</p>
        @endforelse
        {{ $transactions->links() }}
    </section>
@endsection
