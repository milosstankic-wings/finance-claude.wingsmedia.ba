@extends('layouts.app')
@section('title', $direction === 'payable' ? 'Dobavljači' : 'Potraživanja')
@section('content')
    @php
        use App\Domain\Invoices\InvoiceStatus; use App\Domain\Money\Money;
        $badge = ['verified' => '', 'awaiting_approval' => 'warn', 'approved' => 'ok', 'payment_planned' => 'ok', 'partially_paid' => 'warn', 'paid' => 'ok', 'reconciled' => 'ok', 'rejected' => 'bad', 'duplicate' => 'bad', 'cancelled' => 'muted', 'received' => 'muted', 'recognized' => ''];
        $types = ['invoice' => 'Faktura', 'proforma' => 'Predračun', 'advance_invoice' => 'Avansna', 'final_invoice' => 'Konačna', 'credit_note' => 'Knjižno odobrenje'];
    @endphp
    <div class="page-head"><h1>{{ $direction === 'payable' ? 'Dobavljači' : 'Potraživanja' }}</h1><span class="muted">{{ $direction === 'payable' ? 'šta dugujemo, kome i do kada' : 'šta nam duguju' }}</span>
        <div class="actions">@include('partials.export')<a class="btn small" href="{{ route('invoices.partner-accounts') }}">Računi partnera</a><a class="btn small {{ $direction === 'payable' ? 'primary' : '' }}" href="{{ route('invoices.index', ['direction' => 'payable']) }}">Obaveze</a><a class="btn small {{ $direction === 'receivable' ? 'primary' : '' }}" href="{{ route('invoices.index', ['direction' => 'receivable']) }}">Potraživanja</a></div>
    </div>

    @if ($direction === 'payable')@include('partials.supplier-tabs')@endif

    @if ($exposure)
    <div class="grid grid-3">
        @foreach ($exposure as $cur => $e)
        <section class="card">
            <div class="card-title"><h2>Ukupno {{ $cur }}</h2><span class="meta">otvorene + predračuni bez konačne + neiskorišteni avansi</span></div>
            <div class="big-number">{{ Money::format($e['total_obligations'], $cur) }}</div>
            <div class="small muted">fakture {{ Money::format($e['open_invoices'], null) }} · predračuni {{ Money::format($e['open_proformas_without_final'], null) }} · avansi {{ Money::format($e['unused_advances'], null) }}</div>
        </section>
        @endforeach
    </div>
    @endif

    @if ($paidNotReceived->isNotEmpty())
    <section class="card">
        <div class="card-title"><h2>Plaćeno, a nije stiglo</h2><span class="meta">avansi i plaćene narudžbe bez prijema robe</span></div>
        <div class="table-wrap"><table><thead><tr><th>Partner</th><th>Narudžba</th><th class="num">Plaćeno</th><th class="num">Primljeno</th><th class="num">Čeka</th></tr></thead><tbody>
        @foreach ($paidNotReceived as $row)
            <tr><td>{{ $row['invoice']->partner?->name }}</td><td class="mono small">{{ $row['purchase_order']?->number ?? $row['invoice']->order_reference ?? '—' }}</td><td class="num">{{ Money::format($row['paid'], $row['currency']) }}</td><td class="num">{{ Money::format($row['received'], null) }}</td><td class="num"><strong>{{ Money::format($row['outstanding'], null) }}</strong></td></tr>
        @endforeach
        </tbody></table></div>
    </section>
    @endif

    <section class="card">
        <form method="GET" class="actions-row" style="margin-bottom:.75rem">
            <input type="hidden" name="direction" value="{{ $direction }}">
            <a class="btn small {{ $status ? '' : 'primary' }}" href="{{ route('invoices.index', ['direction' => $direction]) }}">Sve ({{ $counts->sum() }})</a>
            <a class="btn small {{ $status === 'open' ? 'primary' : '' }}" href="{{ route('invoices.index', ['direction' => $direction, 'status' => 'open']) }}">Odobreno za plaćanje ({{ collect(InvoiceStatus::OPEN_FOR_PAYMENT)->sum(fn ($s) => $counts[$s] ?? 0) }})</a>
            @foreach (['awaiting_approval', 'verified', 'paid', 'rejected'] as $s)
                @if (($counts[$s] ?? 0) > 0)<a class="btn small {{ $status === $s ? 'primary' : '' }}" href="{{ route('invoices.index', ['direction' => $direction, 'status' => $s]) }}">{{ InvoiceStatus::LABELS[$s] }} ({{ $counts[$s] }})</a>@endif
            @endforeach
            <input type="text" name="q" value="{{ $q }}" placeholder="broj ili partner" style="max-width:240px;margin-left:auto"><button class="btn small" type="submit">Traži</button>
        </form>
        @if (! $scope->allInvoices)<p class="small muted">Vidiš samo obaveze u svom djelokrugu.</p>@endif
        <div class="table-wrap"><table>
            <thead><tr><th>Partner</th><th>Broj</th><th>Tip</th><th>Datum</th><th>Dospijeće</th><th class="num">Iznos</th><th class="num">Otvoreno</th><th>Status</th></tr></thead>
            <tbody>
            @forelse ($invoices as $i)
                @php $overdue = $i->due_date && $i->due_date->isPast() && in_array($i->status, InvoiceStatus::OPEN_FOR_PAYMENT, true); @endphp
                <tr>
                    <td><a href="{{ route('invoices.show', $i) }}">{{ $i->partner?->name ?? '—' }}</a>@if ($i->brand) <span class="muted small">{{ $i->brand }}</span>@endif</td>
                    <td class="mono small">{{ $i->number }}</td>
                    <td class="small">{{ $types[$i->type] ?? $i->type }}@if ($i->is_probable) <span class="badge warn">vjerovatno</span>@endif</td>
                    <td class="small">{{ $i->issue_date?->format('d.m.Y') }}</td>
                    <td class="small {{ $overdue ? 'error' : '' }}">{{ $i->due_date?->format('d.m.Y') ?? 'bez roka' }}@if ($overdue) · kasni {{ (int) $i->due_date->diffInDays(now()) }} d.@endif</td>
                    <td class="num">{{ Money::format($i->gross_amount, $i->currency) }}</td>
                    <td class="num">{{ Money::cmp($i->open_amount, '0') === 0 ? '—' : Money::format($i->open_amount, null) }}</td>
                    <td><span class="badge {{ $badge[$i->status] ?? '' }}">{{ InvoiceStatus::LABELS[$i->status] ?? $i->status }}</span></td>
                </tr>
            @empty
                <tr><td colspan="8" class="muted">Nema obaveza za ovaj filter.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $invoices->links() }}
    </section>
@endsection
