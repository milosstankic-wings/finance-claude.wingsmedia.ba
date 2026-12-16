<?php

namespace App\Http\Controllers;

use App\Domain\Access\Permissions;
use App\Domain\Controls\ControlsService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class ControlsController extends Controller
{
    public function index(Request $request, ControlsService $controls): View
    {
        abort_unless($request->user()->can(Permissions::CONTROLS_VIEW), 403);
        $today = Carbon::now(config('treasury.timezone', 'Europe/Sarajevo'))->startOfDay();
        $result = $controls->collect($request->user()->organization, $today);

        return view('controls.index', ['today' => $today, 'items' => $result['items'], 'info' => $result['info']]);
    }
}
