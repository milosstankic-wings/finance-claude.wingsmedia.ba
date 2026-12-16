<?php

namespace App\Http\Controllers;

use App\Domain\Access\Permissions;
use App\Domain\Access\Scope;
use App\Domain\Invoices\InvoiceStatus;
use App\Domain\Treasury\DecisionQueue;
use App\Domain\Treasury\PlanEventSync;
use App\Models\BankAccount;
use App\Models\Document;
use App\Models\IntegrationHealth;
use App\Models\Invoice;
use App\Models\Scenario;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Početni ekran: jedan broj (koliko smijem potrošiti danas), red odluka, šta čeka koga, stanje izvora.
 */
class TodayController extends Controller
{
    public function index(Request $request, DecisionQueue $queue, PlanEventSync $sync): View
    {
        $user = $request->user();
        $org = $user->organization;
        $today = Carbon::now(config('treasury.timezone', 'Europe/Sarajevo'))->startOfDay();
        $accounts = BankAccount::with(['bank', 'statements' => fn ($q) => $q->where('status', 'accepted')->orderByDesc('statement_date')->limit(1)])
            ->where('organization_id', $org->id)->where('is_active', true)->orderBy('bank_id')->orderBy('currency')->get();

        $spend = null;
        $items = [];
        if ($user->can(Permissions::PLAN_VIEW)) {
            $scenario = Scenario::where('organization_id', $org->id)->orderByDesc('is_default')->first();
            if ($scenario) {
                $sync->sync($org, $today);
                $decision = $queue->today($org, $scenario, $today);
                $spend = $decision['spend'];
                $scope = Scope::forUser($user);
                $items = array_values(array_filter($decision['items'], fn ($i) => $scope->canSeePlanKind($i['source_type'] ?? '')));
            }
        }

        $waiting = [];
        if ($user->can(Permissions::INVOICES_APPROVE)) {
            $waiting['approve'] = Invoice::where('organization_id', $org->id)->where('status', InvoiceStatus::AWAITING_APPROVAL)->count();
        }
        if ($user->can(Permissions::INVOICES_VERIFY)) {
            $waiting['verify'] = Invoice::where('organization_id', $org->id)->whereIn('status', [InvoiceStatus::RECEIVED, InvoiceStatus::RECOGNIZED])->count();
            $waiting['documents'] = Document::where('organization_id', $org->id)->whereIn('status', [Document::STATUS_RECEIVED, Document::STATUS_RECOGNIZED])->whereNull('parent_document_id')->count();
        }

        return view('today.index', [
            'today' => $today,
            'accounts' => $accounts,
            'health' => IntegrationHealth::orderBy('integration')->get(),
            'spend' => $spend,
            'items' => $items,
            'waiting' => $waiting,
        ]);
    }
}
