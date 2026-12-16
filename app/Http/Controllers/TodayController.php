<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\IntegrationHealth;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Početni ekran. U ciklusu 1 prikazuje stanje izvora podataka; brojevi plana dolaze iz Treasury modula kad bude spojen.
 */
class TodayController extends Controller
{
    public function index(Request $request): View
    {
        $orgId = $request->user()->organization_id;
        $accounts = BankAccount::with(['bank', 'statements' => fn ($q) => $q->where('status', 'accepted')->orderByDesc('statement_date')->limit(1)])
            ->where('organization_id', $orgId)->where('is_active', true)->orderBy('bank_id')->orderBy('currency')->get();

        return view('today.index', [
            'accounts' => $accounts,
            'health' => IntegrationHealth::orderBy('integration')->get(),
        ]);
    }
}
