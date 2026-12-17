<!DOCTYPE html>
<html lang="sr-Latn">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Wings Finance') · Wings Finance</title>
    <meta name="theme-color" content="#444EA9">
    <link rel="icon" href="{{ asset('icon.svg') }}" type="image/svg+xml">
    <link rel="alternate icon" href="{{ asset('favicon.ico') }}">
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}">
</head>
<body>
@php
    $nav = [
        ['today', 'Danas', null],
        // jedan modul s dvije kartice: ko ne vidi dokumente, ulazi pravo na obaveze
        [auth()->user()?->can(\App\Domain\Access\Permissions::DOCUMENTS_VIEW) ? 'documents.index' : 'invoices.index', 'Dobavljači', [\App\Domain\Access\Permissions::DOCUMENTS_VIEW, \App\Domain\Access\Permissions::INVOICES_VIEW], ['documents.*', 'invoices.*']],
        ['banking.index', 'Banke', \App\Domain\Access\Permissions::BANK_VIEW],
        ['receivables.index', 'Naplata', [\App\Domain\Access\Permissions::RECEIVABLES_VIEW_ALL, \App\Domain\Access\Permissions::RECEIVABLES_VIEW_ASSIGNED, \App\Domain\Access\Permissions::INVOICES_VIEW]],
        ...(config('courier.enabled') ? [['courier.index', 'Kuriri', \App\Domain\Access\Permissions::COURIER_VIEW]] : []),
        ['plan.index', 'Plan 13 sedmica', \App\Domain\Access\Permissions::PLAN_VIEW],
        ['recurring.index', 'Fiksni troškovi', \App\Domain\Access\Permissions::PLAN_VIEW],
        ['purchasing.index', 'Nabavka', \App\Domain\Access\Permissions::PURCHASING_VIEW],
        ['inventory.index', 'Zalihe', \App\Domain\Access\Permissions::INVENTORY_VIEW],
        ['taxes.index', 'Porezi', \App\Domain\Access\Permissions::TAX_VIEW],
        ['controls.index', 'Kontrole', \App\Domain\Access\Permissions::CONTROLS_VIEW],
        ['settings.index', 'Postavke', null],
        ['help.index', 'Uputstvo', null],
    ];
@endphp
<div class="shell" id="shell">
{{-- Telefon: gornja traka s dugmetom, a meni se otvara s lijeve strane (isto kao u aplikaciji evidencije). --}}
<header class="topbar">
    <img class="logo" src="{{ asset('img/wings-media-logo.svg') }}" alt="Wings Media">
    <span class="topbar-title">@yield('title', 'Wings Finance')</span>
    <button type="button" class="burger" id="burger" aria-label="Otvori meni" aria-expanded="false" aria-controls="sidebar">
        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
    </button>
</header>
<div class="backdrop" id="backdrop" hidden></div>
<nav class="sidebar" id="sidebar" aria-label="Glavna navigacija">
    <div class="brand">
        <img class="logo" src="{{ asset('img/wings-media-logo.svg') }}" alt="Wings Media">
        <span><span class="eyebrow">Finansije</span></span>
    </div>
    @foreach ($nav as $item)
        @php [$route, $label, $perm] = $item; @endphp
        @if (\Illuminate\Support\Facades\Route::has($route) && ($perm === null || (is_array($perm) ? auth()->user()?->canAny($perm) : auth()->user()?->can($perm))))
            <a href="{{ route($route) }}" @if (request()->routeIs($item[3] ?? str_replace('.index', '', $route).'*')) aria-current="page" @endif>{{ $label }}</a>
        @endif
    @endforeach
    <div class="sep"></div>
    <form method="POST" action="{{ route('logout') }}">@csrf<button class="btn small" type="submit">Odjava ({{ auth()->user()?->name }})</button></form>
</nav>
<div class="content">
<main>
    @if (session('status'))<div class="alert ok">{{ session('status') }}</div>@endif
    @if (session('warning'))<div class="alert warn">{{ session('warning') }}</div>@endif
    @if (session('error'))<div class="alert bad">{{ session('error') }}</div>@endif
    @if ($errors->any())<div class="alert bad"><ul style="margin:0;padding-left:1.2rem">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
    @yield('content')
</main>
<footer>Wings Finance ·@if (config('app.demo')) demo sa sintetičkim podacima ·@endif podaci osvježeni {{ now()->timezone('Europe/Sarajevo')->format('d.m.Y H:i') }}</footer>
</div>
</div>
<script>
// Meni na telefonu: otvara ga dugme, a zatvara dodir izvan menija, izbor stavke ili taster Esc.
(function () {
    const shell = document.getElementById('shell'), btn = document.getElementById('burger'), back = document.getElementById('backdrop'), nav = document.getElementById('sidebar');
    function set(open) {
        shell.classList.toggle('nav-open', open);
        back.hidden = !open;
        btn.setAttribute('aria-expanded', String(open));
        btn.setAttribute('aria-label', open ? 'Zatvori meni' : 'Otvori meni');
        document.body.style.overflow = open ? 'hidden' : '';
        if (open) { nav.querySelector('a')?.focus(); } else if (nav.contains(document.activeElement)) { btn.focus(); }
    }
    btn.addEventListener('click', () => set(!shell.classList.contains('nav-open')));
    back.addEventListener('click', () => set(false));
    nav.addEventListener('click', e => { if (e.target.closest('a')) set(false); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && shell.classList.contains('nav-open')) set(false); });
    window.matchMedia('(min-width: 861px)').addEventListener('change', e => { if (e.matches) set(false); });
})();
</script>
@stack('scripts')
</body>
</html>
