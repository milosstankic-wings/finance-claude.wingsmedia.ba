<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Modul Kuriri je isključen dok config courier.enabled nije uključen: ekran i uvoz tada ne postoje. */
class EnsureCourierEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('courier.enabled'), 404);

        return $next($request);
    }
}
