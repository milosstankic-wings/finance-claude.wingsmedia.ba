@extends('layouts.guest')
@section('title', 'Prijava')
@section('content')
    <h1>Prijava</h1>
    <p class="muted small">Pristup samo za zaposlene. Nema javne registracije.</p>
    <form method="POST" action="{{ route('login') }}">
        @csrf
        <div class="field"><label for="email">E-mail</label><input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username"></div>
        <div class="field"><label for="password">Lozinka</label><input id="password" type="password" name="password" required autocomplete="current-password"></div>
        <div class="field"><label><input type="checkbox" name="remember" style="width:auto"> Zapamti me na ovom uređaju</label></div>
        <button class="btn primary big" type="submit">Prijavi se</button>
    </form>
@endsection
