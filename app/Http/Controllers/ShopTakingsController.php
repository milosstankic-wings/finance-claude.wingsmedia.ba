<?php

namespace App\Http\Controllers;

use App\Domain\Access\Permissions;
use App\Domain\Banking\ShopTakings;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/** Pazar radnji po danu (izabrani mjesec) i po mjesecu (ista godina), s izvoda. */
class ShopTakingsController extends Controller
{
    public function index(Request $request, ShopTakings $takings): View
    {
        abort_unless($request->user()->can(Permissions::BANK_VIEW), 403);
        $data = $request->validate(['mjesec' => 'nullable|date_format:Y-m']);
        $organizationId = $request->user()->organization_id;
        $today = Carbon::now(config('treasury.timezone', 'Europe/Sarajevo'));
        $month = isset($data['mjesec']) ? Carbon::createFromFormat('!Y-m', $data['mjesec']) : Carbon::parse($today->toDateString())->startOfMonth();

        return view('banking.takings', [
            'month' => $month,
            'isCurrent' => $month->format('Y-m') === $today->format('Y-m'),
            'days' => $takings->between($organizationId, $month, $month->copy()->endOfMonth()),
            'year' => $takings->between($organizationId, $month->copy()->startOfYear(), $month->copy()->endOfYear(), 'month'),
            'lastBooked' => Transaction::where('organization_id', $organizationId)->where('source_type', 'statement')->where('description', 'like', '%Term ID%')->max('booked_on'),
        ]);
    }
}
