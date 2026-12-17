@extends('layouts.app')
@section('title', 'Dokument #'.$document->id)
@section('content')
    @php
        $labels = ['received' => 'Zaprimljeno', 'recognized' => 'Prepoznato', 'verified' => 'Provjereno', 'awaiting_approval' => 'Čeka odobrenje', 'approved' => 'Odobreno', 'rejected' => 'Odbijeno', 'duplicate' => 'Duplikat', 'split' => 'Razdvojeno'];
        $types = ['invoice' => 'Faktura', 'proforma' => 'Predračun', 'advance_invoice' => 'Avansna faktura', 'final_invoice' => 'Konačna faktura', 'credit_note' => 'Knjižno odobrenje', 'delivery_note' => 'Otpremnica', 'goods_receipt' => 'Prijemnica', 'customs' => 'Carinska deklaracija', 'transport' => 'Transport', 'contract' => 'Ugovor', 'statement' => 'Izvod', 'other' => 'Ostalo', 'unknown' => 'Nepoznato'];
        $f = fn ($name) => $fields[$name] ?? null;
        $conf = function ($name) use ($f) { $x = $f($name); if (! $x || $x->value === null) return '<span class="badge bad">nije prepoznato</span>'; $c = (float) $x->confidence; return $c >= 0.8 ? '<span class="badge ok">pouzdano</span>' : '<span class="badge warn">provjeri ('.round($c * 100).' %)</span>'; };
        $val = fn ($name, $fallback = null) => old($name, $f($name)?->value ?? $fallback);
        $dateVal = function ($v) { if (! $v) return ''; try { return \Illuminate\Support\Carbon::parse($v)->format('Y-m-d'); } catch (\Throwable) { return ''; } };
    @endphp
    <div class="page-head">
        <h1>Dokument #{{ $document->id }}</h1>
        <span class="badge {{ ['verified' => 'ok', 'approved' => 'ok', 'rejected' => 'bad', 'duplicate' => 'bad', 'awaiting_approval' => 'warn'][$document->status] ?? '' }}">{{ $labels[$document->status] ?? $document->status }}</span>
        <span class="muted small">{{ $document->file->original_name }} · {{ $document->pages->count() }} str. · primljeno {{ $document->created_at->timezone('Europe/Sarajevo')->format('d.m.Y H:i') }} · verzija {{ $document->version }}</span>
        <div class="actions"><a class="btn small" href="{{ route('documents.index') }}">Nazad na račune za provjeru</a></div>
    </div>

    @if ($document->isAwaitingOcr())
        <div class="alert warn">Stranice bez tekstualnog sloja čekaju OCR. Polja ispod su samo ona koja su se mogla pročitati; ostalo je prazno, ne nula. Ručni unos je moguć odmah.</div>
    @endif
    @if ($document->possible_duplicate_of)
        <div class="alert bad">Mogući duplikat dokumenta <a href="{{ route('documents.show', $document->possible_duplicate_of) }}">#{{ $document->possible_duplicate_of }}</a> (isti partner i broj). Nikad se ne spaja automatski: provjeri prije potvrde.</div>
    @elseif ($duplicates->isNotEmpty())
        <div class="alert warn">Slični dokumenti: @foreach ($duplicates as $dup)<a href="{{ route('documents.show', $dup) }}">#{{ $dup->id }}</a>@if (! $loop->last), @endif @endforeach</div>
    @endif
    @foreach ($document->pages as $p)
        @if ($p->quality_warnings)
            <div class="alert warn">Stranica {{ $p->page_no }}: {{ collect($p->quality_warnings)->map(fn ($w) => ['blur' => 'mutno', 'cut_edges' => 'odsječeni rubovi', 'glare' => 'odsjaj'][$w] ?? $w)->join(', ') }}. Razmisli o ponovnom snimku.</div>
        @endif
    @endforeach
    @if ($f('organization_tax_id_found')?->value && $val('direction') === 'out')
        <div class="alert warn">Dokument izgleda kao da ga izdaje Wings Media. Ulazna faktura ne smije imati Wings Media kao dobavljača.</div>
    @endif

    <div class="split">
        <section class="card">
            <div class="card-title"><h2>Original</h2><span class="meta"><a href="{{ route('documents.original', $document) }}" target="_blank" rel="noopener">otvori u novom tabu</a></span></div>
            <div class="preview">
                @if ($document->file->isPdf())
                    <iframe src="{{ route('documents.original', $document) }}#toolbar=0" title="Original"></iframe>
                @else
                    <img src="{{ route('documents.original', $document) }}" alt="Original dokumenta">
                @endif
            </div>
            @if ($document->fullText())
                <details style="margin-top:.75rem"><summary>Pročitani tekst</summary><pre class="small" style="white-space:pre-wrap;max-height:300px;overflow:auto">{{ $document->fullText() }}</pre></details>
            @endif
        </section>

        <section class="card">
            <div class="card-title"><h2>Polja</h2><span class="meta">nesigurno je označeno, prazno nije nula</span></div>
            @if ($canVerify)
            <form method="POST" action="{{ route('documents.confirm', $document) }}">
                @csrf
                <div class="grid grid-2">
                    <div class="field"><label>Tip {!! $conf('document_type') !!}</label>
                        <select name="type">@foreach ($types as $k => $l)<option value="{{ $k }}" @selected(old('type', $document->type !== 'unknown' ? $document->type : ($f('document_type')?->value ?? 'invoice')) === $k)>{{ $l }}</option>@endforeach</select></div>
                    <div class="field"><label>Smjer {!! $conf('direction') !!}</label>
                        <select name="direction"><option value="in" @selected(old('direction', $document->direction ?? $f('direction')?->value ?? 'in') === 'in')>Ulazni (dobavljač nama)</option><option value="out" @selected(old('direction', $document->direction ?? $f('direction')?->value) === 'out')>Izlazni (mi kupcu)</option></select></div>
                </div>
                <div class="field"><label>Partner {!! $conf('partner_tax_id') !!} @if ($f('partner_tax_id')?->value)<span class="muted small">JIB iz dokumenta: {{ $f('partner_tax_id')->value }}</span>@endif</label>
                    <select name="partner_id" required><option value="">— izaberi —</option>@foreach ($partners as $p)<option value="{{ $p->id }}" @selected((int) old('partner_id', $document->partner_id) === $p->id)>{{ $p->name }}@if ($p->tax_id) ({{ $p->tax_id }})@endif</option>@endforeach</select></div>
                <div class="grid grid-2">
                    <div class="field"><label>Broj dokumenta {!! $conf('number') !!}</label><input type="text" name="number" value="{{ old('number', $document->number ?? $f('number')?->value) }}" required></div>
                    <div class="field"><label>Valuta {!! $conf('currency') !!}</label><select name="currency">@foreach (['BAM', 'EUR', 'USD'] as $c)<option value="{{ $c }}" @selected(old('currency', $document->currency ?? $f('currency')?->value ?? 'BAM') === $c)>{{ $c }}</option>@endforeach</select></div>
                    <div class="field"><label>Datum dokumenta {!! $conf('issue_date') !!}</label><input type="date" name="document_date" value="{{ old('document_date', $dateVal($document->document_date ?? $f('issue_date')?->value)) }}" required></div>
                    <div class="field"><label>Dospijeće {!! $conf('due_date') !!}</label><input type="date" name="due_date" value="{{ old('due_date', $dateVal($document->due_date ?? $f('due_date')?->value)) }}"></div>
                    <div class="field"><label>Osnovica <span class="muted small">(iz dokumenta)</span></label><input type="text" value="{{ $f('net_amount')?->value !== null ? \App\Domain\Money\Money::format($f('net_amount')->value, null) : 'nije prepoznato' }}" disabled></div>
                    <div class="field"><label>Porez <span class="muted small">(iz dokumenta)</span></label><input type="text" value="{{ $f('tax_amount')?->value !== null ? \App\Domain\Money\Money::format($f('tax_amount')->value, null) : 'nije prepoznato' }}" disabled></div>
                </div>
                <div class="field"><label>Ukupno za plaćanje {!! $conf('total_amount') !!}</label>
                    <input type="text" name="total_amount" inputmode="decimal" value="{{ old('total_amount', $document->total_amount !== null ? \App\Domain\Money\Money::format($document->total_amount, null) : ($f('total_amount')?->value !== null ? \App\Domain\Money\Money::format($f('total_amount')->value, null) : '')) }}" placeholder="1.234,56" required>
                    @if ($f('is_negative')?->value)<div class="small muted">Dokument sadrži negativan iznos (knjižno odobrenje?).</div>@endif
                    @if ($f('net_amount')?->value !== null && $f('tax_amount')?->value !== null && $f('total_amount')?->value !== null && \App\Domain\Money\Money::cmp(\App\Domain\Money\Money::round(\App\Domain\Money\Money::add($f('net_amount')->value, $f('tax_amount')->value)), \App\Domain\Money\Money::round($f('total_amount')->value)) !== 0)
                        <div class="error">Osnovica + porez ≠ ukupno prema pročitanim poljima. Provjeri original i objasni razliku.</div>
                    @endif
                </div>
                @if ($f('iban')?->value)<p class="small">Račun na dokumentu: <span class="mono">{{ $f('iban')->value }}</span> <span class="muted">(provjera promjene računa radi se pri odobrenju obaveze)</span></p>@endif
                <div class="field"><label>Napomena / razlog ispravke</label><input type="text" name="reason" value="{{ old('reason') }}" placeholder="obavezno ako se zbir ne slaže"></div>
                <div class="actions-row">
                    <button class="btn primary" type="submit">Potvrdi zaglavlje</button>
                    <span class="muted small">Stavke mogu čekati; nepotpune stavke se ne koriste za profitabilnost.</span>
                </div>
            </form>
            <form method="POST" action="{{ route('documents.reject', $document) }}" style="margin-top:1rem" onsubmit="return confirm('Odbiti dokument?')">
                @csrf
                <div class="actions-row"><input type="text" name="reason" placeholder="razlog odbijanja" required style="max-width:320px"><button class="btn small danger" type="submit">Odbij</button></div>
            </form>
            @else
                <table><tbody>
                    <tr><td>Tip</td><td>{{ $types[$document->type] ?? $document->type }}</td></tr>
                    <tr><td>Smjer</td><td>{{ $document->direction === 'in' ? 'ulazni' : ($document->direction === 'out' ? 'izlazni' : '—') }}</td></tr>
                    <tr><td>Partner</td><td>{{ $document->partner?->name ?? '—' }}</td></tr>
                    <tr><td>Broj</td><td class="mono">{{ $document->number ?? '—' }}</td></tr>
                    <tr><td>Datum</td><td>{{ $document->document_date?->format('d.m.Y') ?? '—' }}</td></tr>
                    <tr><td>Dospijeće</td><td>{{ $document->due_date?->format('d.m.Y') ?? '—' }}</td></tr>
                    <tr><td>Ukupno</td><td class="num">{{ $document->total_amount !== null ? \App\Domain\Money\Money::format($document->total_amount, $document->currency) : 'nepoznato' }}</td></tr>
                    @if ($document->verified_at)<tr><td>Potvrdio</td><td>{{ $document->verifier?->name }} · {{ $document->verified_at->timezone('Europe/Sarajevo')->format('d.m.Y H:i') }}</td></tr>@endif
                    @if ($document->reject_reason)<tr><td>Razlog odbijanja</td><td>{{ $document->reject_reason }}</td></tr>@endif
                </tbody></table>
                @if ($document->invoices->isNotEmpty())
                    <p style="margin-top:.75rem">Obaveza: @foreach ($document->invoices as $inv)<a href="{{ \Illuminate\Support\Facades\Route::has('invoices.show') ? route('invoices.show', $inv) : '#' }}">#{{ $inv->id }} {{ $inv->number }}</a> @endforeach</p>
                @endif
            @endif

            <details style="margin-top:1rem"><summary>Sva prepoznata polja ({{ $document->fields->count() }})</summary>
                <div class="table-wrap"><table><thead><tr><th>Polje</th><th>Vrijednost</th><th>Pouzdanost</th><th>Izvor</th><th>Str.</th></tr></thead><tbody>
                @foreach ($document->fields->sortBy('field') as $x)
                    <tr><td class="small">{{ $x->field }}</td><td class="small">{{ $x->value ?? 'null' }}</td><td class="small">{{ $x->confidence !== null ? round((float) $x->confidence * 100).' %' : '—' }}</td><td class="small">{{ $x->source }}</td><td class="small">{{ $x->page_no ?? '—' }}</td></tr>
                @endforeach
                </tbody></table></div>
            </details>
            @if ($document->ocrJobs->isNotEmpty())
                <details><summary>OCR poslovi ({{ $document->ocrJobs->count() }})</summary>
                    <ul class="small">@foreach ($document->ocrJobs as $j)<li>str. {{ $j->page_no }}: {{ $j->status }} ({{ $j->adapter }}{{ $j->tool_version ? ' '.$j->tool_version : '' }}){{ $j->error ? ' · '.$j->error : '' }}</li>@endforeach</ul>
                </details>
            @endif
        </section>
    </div>
@endsection
