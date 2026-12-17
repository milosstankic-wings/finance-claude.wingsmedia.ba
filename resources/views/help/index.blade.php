@extends('layouts.app')
@section('title', 'Uputstvo')
@section('content')
    <div class="page-head"><h1>Uputstvo</h1><span class="muted">šta je šta u aplikaciji</span></div>

    @if ($canUpload || $canImport)
    <section class="card">
        <h2>Šta radiš svaki dan</h2>
        <ol class="help-list">
            @if ($canImport)<li>Ubaci nove bankovne izvode u <a href="{{ route('banking.index') }}">Banke</a>.</li>@endif
            @if ($canUpload)<li>Ubaci nove račune dobavljača u <a href="{{ route('documents.index') }}">Dobavljače</a> i potvrdi ih.</li>@endif
            @can(\App\Domain\Access\Permissions::BANK_RECONCILE)<li>U <a href="{{ route('banking.reconciliation') }}">Uparivanju</a> spoji uplate koje aplikacija nije mogla sama.</li>@endcan
            @can(\App\Domain\Access\Permissions::CONTROLS_VIEW)<li>Pogledaj <a href="{{ route('controls.index') }}">Kontrole</a>. Ako nešto piše, riješi to ili javi Milošu.</li>@endcan
        </ol>
    </section>
    @endif

    <div class="grid grid-2">
        @foreach ($modules as [$route, $label, , $what, $points])
            <section class="card" style="margin:0">
                <h2><a href="{{ route($route) }}">{{ $label }}</a></h2>
                <p>{{ $what }}</p>
                <ul class="help-list">@foreach ($points as $p)<li>{{ $p }}</li>@endforeach</ul>
            </section>
        @endforeach
    </div>

    <section class="card" style="margin-top:1rem">
        <h2>Dobro je znati</h2>
        <ul class="help-list">
            <li>Prazno polje ne znači nula. Znači da podatak još ne znamo.</li>
            <li>Ništa se ne briše zauvijek. Ako pogriješiš, može se ispraviti.</li>
            <li>Aplikacija ništa ne plaća i ništa ne mijenja u PANTHEON-u.</li>
            <li>Ako nisi siguran ili sigurna, ne potvrđuj. Pitaj Miloša.</li>
        </ul>
    </section>
@endsection
