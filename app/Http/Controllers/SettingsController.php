<?php

namespace App\Http\Controllers;

use App\Domain\Access\Permissions;
use App\Domain\Audit\Audit;
use App\Domain\Money\Money;
use App\Domain\Settings\Settings;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SettingsController extends Controller
{
    private const EDITABLE = [
        Settings::RESERVE_BAM => ['Obavezna rezerva', 'KM, nikad se ne troši u planu', 'money'],
        Settings::PROFIT_GOAL_BAM => ['Cilj dobiti mjesečno', 'KM, cilj, ne obaveza ni pravo na isplatu', 'money'],
        Settings::HORIZON_DAYS => ['Konzervativni horizont', 'dana, za „koliko smijem danas“', 'int'],
        Settings::STATEMENT_MAX_AGE_DAYS => ['Najstariji prihvatljiv izvod', 'dana; stariji = „Nije moguće potvrditi“', 'int'],
        Settings::APPROVAL_THRESHOLD_BAM => ['Prag odobrenja', 'KM; prazno = sve obaveze traže odobrenje', 'money_nullable'],
    ];

    public function index(Request $request, Settings $settings): View
    {
        $user = $request->user();
        $orgId = $user->organization_id;
        $rows = [];
        foreach (self::EDITABLE as $key => [$label, $hint]) {
            $rows[$key] = ['label' => $label, 'hint' => $hint, 'value' => $settings->get($key, $orgId)];
        }

        return view('settings.index', [
            'user' => $user->load('roles'),
            'settings' => $rows,
            'history' => Setting::with('creator')->where(fn ($q) => $q->where('organization_id', $orgId)->orWhereNull('organization_id'))->orderByDesc('valid_from')->limit(30)->get(),
            'users' => $user->can(Permissions::USERS_MANAGE) ? User::with('roles')->orderBy('name')->get() : collect(),
        ]);
    }

    /** Novi nalog za zaposlenog. Direktor zada početnu lozinku, a korisnik je promijeni poslije prve prijave. */
    public function storeUser(Request $request, Audit $audit): RedirectResponse
    {
        abort_unless($request->user()->can(Permissions::USERS_MANAGE), 403);
        $data = $request->validate([
            'new_name' => 'required|string|max:255', 'new_email' => 'required|email|max:255|unique:users,email',
            'new_role' => ['required', Rule::in(array_keys(Permissions::roles()))], 'new_password' => 'required|string|min:12|confirmed',
        ], ['new_email.unique' => 'Nalog s tim mejlom već postoji.', 'new_password.min' => 'Lozinka mora imati najmanje 12 znakova.', 'new_password.confirmed' => 'Ponovljena lozinka se razlikuje.']);
        $user = DB::transaction(function () use ($data, $request, $audit) {
            $user = User::create(['name' => $data['new_name'], 'email' => mb_strtolower($data['new_email']), 'password' => $data['new_password'],
                'organization_id' => $request->user()->organization_id, 'is_active' => true]);
            $user->syncRoles([$data['new_role']]);
            $audit->record('user.created', $user, null, ['role' => $data['new_role']]);

            return $user;
        });

        return back()->with('status', "Nalog za {$user->name} je otvoren. Lozinku neka promijeni u Postavkama i uključi MFA.");
    }

    public function update(Request $request, Settings $settings, Audit $audit): RedirectResponse
    {
        abort_unless($request->user()->can(Permissions::SETTINGS_MANAGE), 403);
        $data = $request->validate(['values' => 'required|array', 'reason' => 'required|string|max:255']);
        $orgId = $request->user()->organization_id;
        $changed = 0;

        foreach ($data['values'] as $key => $raw) {
            if (! isset(self::EDITABLE[$key])) {
                continue;
            }
            $type = self::EDITABLE[$key][2];
            $raw = trim((string) $raw);
            $value = match ($type) {
                'int' => ctype_digit($raw) ? (int) $raw : null,
                'money' => Money::parse($raw) !== null ? Money::round(Money::parse($raw)) : null,
                'money_nullable' => $raw === '' ? null : (Money::parse($raw) !== null ? Money::round(Money::parse($raw)) : false),
            };
            if ($value === false || ($value === null && $type !== 'money_nullable')) {
                return back()->withErrors(['values' => 'Neispravna vrijednost za '.self::EDITABLE[$key][0].'.']);
            }
            $current = $settings->get($key, $orgId);
            if ((string) $current === (string) $value) {
                continue;
            }
            $settings->set($key, $value, $orgId, $request->user()->id, $data['reason']);
            $audit->record('settings.update', null, [$key => $current], [$key => $value], $data['reason']);
            $changed++;
        }

        return back()->with('status', $changed ? "Sačuvano: $changed promjena." : 'Nema promjena.');
    }
}
