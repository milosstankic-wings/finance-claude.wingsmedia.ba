@extends('layouts.app')
@section('title', 'Dobavljači')
@section('content')
    @php
        $labels = ['received' => 'Zaprimljeno', 'recognized' => 'Prepoznato', 'verified' => 'Provjereno', 'awaiting_approval' => 'Čeka odobrenje', 'approved' => 'Odobreno', 'rejected' => 'Odbijeno', 'duplicate' => 'Duplikat', 'split' => 'Razdvojeno'];
        $badge = ['received' => 'muted', 'recognized' => '', 'verified' => 'ok', 'awaiting_approval' => 'warn', 'approved' => 'ok', 'rejected' => 'bad', 'duplicate' => 'bad', 'split' => 'muted'];
        $types = ['invoice' => 'Faktura', 'proforma' => 'Predračun', 'advance_invoice' => 'Avansna faktura', 'final_invoice' => 'Konačna faktura', 'credit_note' => 'Knjižno odobrenje', 'delivery_note' => 'Otpremnica', 'goods_receipt' => 'Prijemnica', 'customs' => 'Carinska deklaracija', 'transport' => 'Transport', 'contract' => 'Ugovor', 'statement' => 'Izvod', 'other' => 'Ostalo', 'unknown' => 'Nepoznato'];
    @endphp
    <div class="page-head"><h1>Dobavljači</h1><span class="muted">novi računi: ubaci, uporedi, potvrdi</span><div class="actions">@include('partials.export')</div></div>
    @include('partials.supplier-tabs')

    @can(\App\Domain\Access\Permissions::DOCUMENTS_UPLOAD)
    <form method="POST" action="{{ route('documents.store') }}" enctype="multipart/form-data" id="uploadForm">
        @csrf
        <div class="capture">
            <label class="btn primary big" for="captureInput">📷 Slikaj fakturu</label>
            <input id="captureInput" class="capture" type="file" name="files[]" accept="image/*,application/pdf" capture="environment" multiple onchange="document.getElementById('uploadForm').submit()">
        </div>
        <div class="dropzone desktop-only" id="dropzone">
            <p><strong>Prevuci fajlove ovdje</strong> ili <label for="fileInput" style="display:inline;color:var(--brand);cursor:pointer">izaberi sa računara</label>.</p>
            <p class="small">PDF, JPEG, PNG do {{ config('documents.max_size_mb') }} MB. HEIC trenutno nije podržan: pošalji JPEG. Više faktura u jednom PDF-u možeš razdvojiti nakon prijema.</p>
            <input id="fileInput" type="file" name="files[]" accept="image/*,application/pdf" multiple style="display:none" onchange="document.getElementById('uploadForm').submit()">
        </div>
    </form>
    @endcan

    <section class="card">
        <form method="GET" class="actions-row" style="margin-bottom:.75rem">
            <a class="btn small {{ $status ? '' : 'primary' }}" href="{{ route('documents.index') }}">Sve ({{ $counts->sum() }})</a>
            @foreach (['received', 'recognized', 'verified', 'awaiting_approval', 'approved', 'rejected', 'duplicate'] as $s)
                @if (($counts[$s] ?? 0) > 0)
                    <a class="btn small {{ $status === $s ? 'primary' : '' }}" href="{{ route('documents.index', ['status' => $s, 'q' => $q]) }}">{{ $labels[$s] }} ({{ $counts[$s] }})</a>
                @endif
            @endforeach
            <input type="text" name="q" value="{{ $q }}" placeholder="broj, partner, naziv fajla" style="max-width:260px;margin-left:auto">
            <button class="btn small" type="submit">Traži</button>
        </form>
        <div class="table-wrap"><table>
            <thead><tr><th>#</th><th>Primljeno</th><th>Tip</th><th>Partner</th><th>Broj</th><th>Datum</th><th>Dospijeće</th><th class="num">Iznos</th><th>Status</th><th>Unio</th></tr></thead>
            <tbody>
            @forelse ($documents as $d)
                <tr>
                    <td><a href="{{ route('documents.show', $d) }}">#{{ $d->id }}</a></td>
                    <td class="small">{{ $d->created_at->timezone('Europe/Sarajevo')->format('d.m.Y H:i') }}</td>
                    <td>{{ $types[$d->type] ?? $d->type }}@if ($d->direction) <span class="muted small">({{ $d->direction === 'in' ? 'ulazni' : 'izlazni' }})</span>@endif</td>
                    <td>{{ $d->partner?->name ?? '—' }}</td>
                    <td class="mono small">{{ $d->number ?? '—' }}</td>
                    <td class="small">{{ $d->document_date?->format('d.m.Y') ?? '—' }}</td>
                    <td class="small">{{ $d->due_date?->format('d.m.Y') ?? '—' }}</td>
                    <td class="num">{{ $d->total_amount !== null ? \App\Domain\Money\Money::format($d->total_amount, $d->currency) : 'nepoznato' }}</td>
                    <td><span class="badge {{ $badge[$d->status] ?? '' }}">{{ $labels[$d->status] ?? $d->status }}</span>@if ($d->possible_duplicate_of) <span class="badge bad">mogući duplikat</span>@endif</td>
                    <td class="small">{{ $d->creator?->name ?? ($d->file->source === 'mail' ? 'mejl' : 'sistem') }}</td>
                </tr>
            @empty
                <tr><td colspan="10" class="muted">Nema dokumenata za ovaj filter.</td></tr>
            @endforelse
            </tbody>
            @if ($documents->count())
            <tfoot><tr><td colspan="7">Zbir filtriranog (samo KM, poznati iznosi)</td><td class="num">{{ \App\Domain\Money\Money::format($sumFiltered) }}</td><td colspan="2"></td></tr></tfoot>
            @endif
        </table></div>
        {{ $documents->links() }}
    </section>
@endsection
@push('scripts')
<script>
(function () {
    var dz = document.getElementById('dropzone'), input = document.getElementById('fileInput');
    if (!dz) return;
    ['dragenter', 'dragover'].forEach(function (ev) { dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.add('active'); }); });
    ['dragleave', 'drop'].forEach(function (ev) { dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.remove('active'); }); });
    dz.addEventListener('drop', function (e) { if (e.dataTransfer.files.length) { input.files = e.dataTransfer.files; document.getElementById('uploadForm').submit(); } });
})();
</script>
@endpush
