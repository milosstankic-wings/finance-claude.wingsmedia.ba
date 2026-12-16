@extends('layouts.guest')
@section('title', 'Potvrda prijave')
@section('content')
    <h1>Potvrda prijave</h1>
    <p class="muted small">Unesi kod iz aplikacije za autentikaciju (TOTP) ili jedan od kodova za oporavak.</p>
    <form method="POST" action="{{ route('two-factor.login.store') }}">
        @csrf
        <div class="field"><label for="code">Kod iz aplikacije</label><input id="code" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" autofocus></div>
        <details><summary>Nemam telefon, koristim kod za oporavak</summary>
            <div class="field" style="margin-top:.5rem"><label for="recovery_code">Kod za oporavak</label><input id="recovery_code" type="text" name="recovery_code" autocomplete="off"></div>
        </details>
        <button class="btn primary big" type="submit" style="margin-top:1rem">Potvrdi</button>
    </form>
@endsection
