@extends('layouts.app')
@section('title', 'Računi partnera')
@section('content')
    @php $labels = ['unverified' => ['warn', 'nepotvrđen'], 'verified' => ['ok', 'potvrđen'], 'replaced' => ['muted', 'zamijenjen'], 'rejected' => ['bad', 'odbijen']]; @endphp
    <div class="page-head"><h1>Računi partnera</h1><span class="muted">promjena računa dobavljača se potvrđuje telefonom ili poznatim kontaktom, nikad mejlom; potvrđuje druga osoba</span>
        <div class="actions"><a class="btn small" href="{{ route('invoices.index') }}">Nazad na Za plaćanje</a></div></div>

    <section class="card">
        <div class="actions-row" style="margin-bottom:.75rem">
            @foreach (['unverified', 'verified', 'replaced', 'rejected', 'all'] as $s)
                <a class="btn small {{ $status === $s ? 'primary' : '' }}" href="{{ route('invoices.partner-accounts', ['status' => $s]) }}">{{ $s === 'all' ? 'Svi' : ucfirst($labels[$s][1]) }} ({{ $s === 'all' ? $counts->sum() : ($counts[$s] ?? 0) }})</a>
            @endforeach
        </div>
        <div class="table-wrap"><table>
            <thead><tr><th>Partner</th><th>Račun</th><th>Verzija</th><th>Status</th><th>Unio</th><th>Prethodni potvrđeni</th><th>Otvorene obaveze</th>@if ($canVerify)<th>Odluka</th>@endif</tr></thead>
            <tbody>
            @forelse ($accounts as $a)
                @php $prev = $previous[$a->id]; @endphp
                <tr>
                    <td><strong>{{ $a->partner->name }}</strong></td>
                    <td class="mono small">{{ $a->iban ?? $a->account_number }}@if ($a->bank_name)<div class="muted">{{ $a->bank_name }}</div>@endif @if ($a->currency)<span class="muted">{{ $a->currency }}</span>@endif</td>
                    <td class="small">v{{ $a->version }}</td>
                    <td><span class="badge {{ $labels[$a->status][0] ?? '' }}">{{ $labels[$a->status][1] ?? $a->status }}</span>@if ($a->verified_at)<div class="small muted">{{ $a->verifiedBy?->name }} · {{ $a->verified_at->timezone('Europe/Sarajevo')->format('d.m.Y') }}</div>@endif</td>
                    <td class="small">{{ $a->enteredBy?->name ?? 'sistem' }} · {{ $a->created_at->format('d.m.Y') }}@if ($a->sourceDocument)<div><a href="{{ route('documents.show', $a->sourceDocument) }}">dokument #{{ $a->source_document_id }}</a></div>@endif</td>
                    <td class="mono small">{{ $prev ? ($prev->iban ?? $prev->account_number).' (v'.$prev->version.')' : '—' }}@if ($prev && $a->status === 'unverified')<div class="error">promjena računa: provjeri drugim kanalom</div>@endif</td>
                    <td class="num">{{ $a->open_invoices_count ?: '—' }}</td>
                    @if ($canVerify)
                    <td>
                        @if ($a->status === 'unverified')
                            @if ($a->entered_by === auth()->id())
                                <span class="small muted">Unio si ga ti; potvrđuje druga osoba.</span>
                            @else
                            <form method="POST" action="{{ route('invoices.partner-accounts.verify', $a) }}" class="decision-form">@csrf
                                <input type="text" name="reason" placeholder="kako je provjereno (npr. telefon, Ivana, 12.12.)" required minlength="5">
                                @if ($prev)<label class="small"><input type="checkbox" name="retire_previous" value="1" checked> povuci prethodni račun</label>@endif
                                <div class="actions-row"><button class="btn small primary">Potvrdi</button><button class="btn small danger" formaction="{{ route('invoices.partner-accounts.reject', $a) }}" formnovalidate onclick="return this.form.reason.value.length >= 5 || (alert('Upiši razlog.'), false)">Odbij</button></div>
                            </form>
                            @endif
                        @elseif ($a->status === 'verified')
                            <form method="POST" action="{{ route('invoices.partner-accounts.retire', $a) }}" class="decision-form" onsubmit="return confirm('Povući račun iz upotrebe?')">@csrf
                                <input type="text" name="reason" placeholder="razlog povlačenja" required minlength="5"><button class="btn small">Povuci</button>
                            </form>
                        @endif
                    </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="8" class="muted">Nema računa u ovom statusu.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>

    @if ($canEnter)
    <section class="card">
        <div class="card-title"><h2>Unesi račun partnera</h2><span class="meta">ulazi kao nepotvrđen; obaveza na nepotvrđen račun ne ide na plaćanje</span></div>
        <form method="POST" action="{{ route('invoices.partner-accounts.store') }}" class="grid grid-4">@csrf
            <div class="field"><label>Partner</label><select name="partner_id" required><option value="">— izaberi —</option>@foreach ($partners as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select></div>
            <div class="field"><label>IBAN</label><input type="text" name="iban" placeholder="BA39 ..."></div>
            <div class="field"><label>Broj računa (ako nema IBAN)</label><input type="text" name="account_number"></div>
            <div class="field"><label>Banka</label><input type="text" name="bank_name"></div>
            <div class="field"><label>Valuta</label><select name="currency"><option value="">iz partnera</option><option>BAM</option><option>EUR</option><option>USD</option></select></div>
            <div class="field" style="align-self:end"><button class="btn primary">Unesi</button></div>
        </form>
    </section>
    @endif
@endsection
