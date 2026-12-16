@extends('layouts.guest')
@section('title', 'Potvrda lozinke')
@section('content')
    <h1>Potvrdi lozinku</h1>
    <p class="muted small">Ova radnja traži ponovni unos lozinke.</p>
    <form method="POST" action="{{ route('password.confirm.store') }}">
        @csrf
        <div class="field"><label for="password">Lozinka</label><input id="password" type="password" name="password" required autofocus autocomplete="current-password"></div>
        <button class="btn primary big" type="submit">Potvrdi</button>
    </form>
@endsection
