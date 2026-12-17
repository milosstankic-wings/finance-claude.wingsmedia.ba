<!DOCTYPE html>
<html lang="sr-Latn">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Wings Finance') · Wings Finance</title>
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
<div class="shell">
<header class="sidebar" id="sidebar">
    <div class="sidebar-head">
        <a class="brand" href="{{ route('today') }}"><img src="{{ asset('img/wings-media-logo.svg') }}" alt="Wings Media"><span>Finance</span></a>
        <button class="btn small menu-toggle" type="button" aria-controls="sidebar" aria-expanded="false" onclick="this.setAttribute('aria-expanded', document.getElementById('sidebar').classList.toggle('open'))">Meni</button>
    </div>
        <nav class="nav" aria-label="Glavna navigacija">
            @foreach ($nav as $item)
                @php [$route, $label, $perm] = $item; @endphp
                @if (\Illuminate\Support\Facades\Route::has($route) && ($perm === null || (is_array($perm) ? auth()->user()?->canAny($perm) : auth()->user()?->can($perm))))
                    <a href="{{ route($route) }}" class="{{ request()->routeIs($item[3] ?? str_replace('.index', '', $route).'*') ? 'active' : '' }}">{{ $label }}</a>
                @endif
            @endforeach
        </nav>
        <div class="user">
            <span class="muted">{{ auth()->user()?->name }}</span>
            <form method="POST" action="{{ route('logout') }}">@csrf<button class="btn small" type="submit">Odjava</button></form>
        </div>
</header>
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
@stack('scripts')
</body>
</html>
