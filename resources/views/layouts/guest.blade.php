<!DOCTYPE html>
<html lang="sr-Latn">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title', 'Prijava') · Wings Finance</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
</head>
<body>
<main>
    <div class="auth">
        <div class="logo"><img src="{{ asset('img/wings-media-logo.svg') }}" alt="Wings Media" style="height:48px;display:block;margin:0 auto .5rem"><span style="color:var(--indigo)">Finance</span></div>
        <div class="card">
            @if (session('status'))<div class="alert ok">{{ session('status') }}</div>@endif
            @if ($errors->any())<div class="alert bad">{{ $errors->first() }}</div>@endif
            @yield('content')
        </div>
    </div>
</main>
</body>
</html>
