@extends('layouts.app')
@section('title', 'Postavke')
@section('content')
    <div class="page-head"><h1>Postavke</h1></div>

    <div class="grid grid-2">
        <section class="card">
            <div class="card-title"><h2>Moj nalog</h2></div>
            <p><strong>{{ $user->name }}</strong><br><span class="muted">{{ $user->email }} · {{ $user->roles->pluck('name')->map(fn ($r) => ucfirst(str_replace('_', ' ', $r)))->join(', ') ?: 'bez uloge' }}</span></p>

            <h3>Dvostruka autentikacija (MFA)</h3>
            @if ($user->two_factor_confirmed_at)
                <p><span class="badge ok">Uključena</span> <span class="muted small">od {{ $user->two_factor_confirmed_at->timezone('Europe/Sarajevo')->format('d.m.Y') }}</span></p>
                <div class="actions-row">
                    <form method="POST" action="{{ url('/user/two-factor-recovery-codes') }}">@csrf<button class="btn small" type="submit">Novi kodovi za oporavak</button></form>
                    <form method="POST" action="{{ url('/user/two-factor-authentication') }}">@csrf @method('DELETE')<button class="btn small danger" type="submit">Isključi</button></form>
                </div>
                @if (session('status') === 'two-factor-authentication-enabled' || session('status') === 'recovery-codes-generated')
                    <div class="alert info" style="margin-top:.75rem">Kodovi za oporavak (sačuvaj ih na sigurno, svaki radi jednom):
                        <pre class="mono" style="margin:.5rem 0 0">{{ collect(json_decode(decrypt($user->two_factor_recovery_codes), true))->join("\n") }}</pre></div>
                @endif
            @elseif ($user->two_factor_secret)
                <p><span class="badge warn">Čeka potvrdu</span></p>
                <p class="small">Skeniraj kod aplikacijom (Microsoft Authenticator, Google Authenticator, 1Password) pa unesi šestocifreni kod.</p>
                <div class="qr">{!! $user->twoFactorQrCodeSvg() !!}</div>
                <p class="small muted">Ručni unos: <span class="mono">{{ decrypt($user->two_factor_secret) }}</span></p>
                <form method="POST" action="{{ url('/user/confirmed-two-factor-authentication') }}">@csrf
                    <div class="field"><label for="code">Kod iz aplikacije</label><input id="code" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" required></div>
                    <button class="btn primary" type="submit">Potvrdi MFA</button>
                </form>
            @else
                <p><span class="badge bad">Isključena</span> <span class="small muted">Obavezna za sve naloge prije stvarne upotrebe.</span></p>
                <form method="POST" action="{{ url('/user/two-factor-authentication') }}">@csrf<button class="btn primary" type="submit">Uključi MFA</button></form>
            @endif

            <h3 style="margin-top:1.25rem">Promjena lozinke</h3>
            <form method="POST" action="{{ url('/user/password') }}">@csrf @method('PUT')
                <div class="field"><label for="current_password">Trenutna lozinka</label><input id="current_password" type="password" name="current_password" autocomplete="current-password" required></div>
                <div class="field"><label for="password">Nova lozinka</label><input id="password" type="password" name="password" autocomplete="new-password" required></div>
                <div class="field"><label for="password_confirmation">Ponovi novu lozinku</label><input id="password_confirmation" type="password" name="password_confirmation" autocomplete="new-password" required></div>
                <button class="btn" type="submit">Promijeni lozinku</button>
            </form>
        </section>

        <section class="card">
            <div class="card-title"><h2>Poslovna pravila</h2><span class="meta">verzionisano, svaka promjena ima razlog</span></div>
            @can(\App\Domain\Access\Permissions::SETTINGS_MANAGE)
                <form method="POST" action="{{ route('settings.update') }}">@csrf
                    @foreach ($settings as $key => $row)
                        <div class="field">
                            <label for="s_{{ $loop->index }}">{{ $row['label'] }} <span class="muted">({{ $row['hint'] }})</span></label>
                            <input id="s_{{ $loop->index }}" type="text" name="values[{{ $key }}]" value="{{ $row['value'] }}" inputmode="decimal">
                        </div>
                    @endforeach
                    <div class="field"><label for="reason">Razlog promjene</label><input id="reason" type="text" name="reason" required placeholder="npr. nova rata kredita od januara"></div>
                    <button class="btn primary" type="submit">Sačuvaj</button>
                </form>
            @else
                <table><tbody>
                @foreach ($settings as $key => $row)
                    <tr><td>{{ $row['label'] }}</td><td class="num">{{ $row['value'] ?? 'nije podešeno' }}</td></tr>
                @endforeach
                </tbody></table>
                <p class="small muted">Promjene radi direktor.</p>
            @endcan

            <h3 style="margin-top:1.25rem">Istorija promjena</h3>
            <div class="table-wrap"><table>
                <thead><tr><th>Kada</th><th>Postavka</th><th class="num">Vrijednost</th><th>Ko</th><th>Razlog</th></tr></thead>
                <tbody>
                @forelse ($history as $h)
                    <tr><td class="small">{{ $h->valid_from->timezone('Europe/Sarajevo')->format('d.m.Y H:i') }}</td><td class="small">{{ $h->key }}</td><td class="num small">{{ is_array($h->value['v'] ?? null) ? json_encode($h->value['v']) : ($h->value['v'] ?? '') }}</td><td class="small">{{ $h->creator?->name ?? 'sistem' }}</td><td class="small">{{ $h->reason }}</td></tr>
                @empty
                    <tr><td colspan="5" class="muted">Nema promjena.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </section>
    </div>

    @can(\App\Domain\Access\Permissions::USERS_MANAGE)
    <section class="card">
        <div class="card-title"><h2>Korisnici i uloge</h2><span class="meta">{{ $users->count() }} naloga</span></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Ime</th><th>E-mail</th><th>Uloga</th><th>MFA</th><th>Aktivan</th><th>Posljednja prijava</th></tr></thead>
            <tbody>
            @foreach ($users as $u)
                <tr><td>{{ $u->name }}</td><td class="small">{{ $u->email }}</td><td>{{ $u->roles->pluck('name')->join(', ') }}</td>
                    <td>@if ($u->two_factor_confirmed_at)<span class="badge ok">da</span>@else<span class="badge bad">ne</span>@endif</td>
                    <td>{{ $u->is_active ? 'da' : 'ne' }}</td><td class="small">{{ $u->last_login_at?->timezone('Europe/Sarajevo')->format('d.m.Y H:i') ?? 'nikad' }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
        <details style="margin-top:1rem" @if ($errors->hasAny(['new_name', 'new_email', 'new_role', 'new_password'])) open @endif>
            <summary>Dodaj korisnika</summary>
            <form method="POST" action="{{ route('settings.users.store') }}" style="margin-top:.75rem;max-width:420px">@csrf
                <div class="field"><label for="new_name">Ime i prezime</label><input id="new_name" type="text" name="new_name" value="{{ old('new_name') }}" required></div>
                <div class="field"><label for="new_email">Mejl za prijavu</label><input id="new_email" type="email" name="new_email" value="{{ old('new_email') }}" autocomplete="off" required></div>
                <div class="field"><label for="new_role">Uloga</label><select id="new_role" name="new_role" required>
                    @foreach (['administracija' => 'Administracija (izvodi, računi, uparivanje)', 'knjigovodja' => 'Knjigovođa', 'veleprodaja' => 'Veleprodaja (svoji kupci)', 'nabavka' => 'Nabavka i skladište', 'marketing' => 'Marketing', 'tehnicki_admin' => 'Tehnički administrator', 'direktor' => 'Direktor (vidi i mijenja sve)'] as $r => $l)
                        <option value="{{ $r }}" @selected(old('new_role', 'administracija') === $r)>{{ $l }}</option>
                    @endforeach
                </select></div>
                <div class="field"><label for="new_password">Početna lozinka (najmanje 12 znakova)</label><input id="new_password" type="password" name="new_password" autocomplete="new-password" minlength="12" required></div>
                <div class="field"><label for="new_password_confirmation">Ponovi lozinku</label><input id="new_password_confirmation" type="password" name="new_password_confirmation" autocomplete="new-password" required></div>
                <button class="btn primary" type="submit">Otvori nalog</button>
            </form>
        </details>
    </section>
    @endcan
@endsection
