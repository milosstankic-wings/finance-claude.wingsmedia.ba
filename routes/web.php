<?php

use Illuminate\Support\Facades\Route;

// Navigacija prve verzije: Danas | Fakture | Banke | Obaveze i naplata | Plan 13 sedmica | Kontrole | Postavke
foreach (['auth', 'today', 'documents', 'invoices', 'receivables', 'banking', 'plan', 'recurring', 'purchasing', 'inventory', 'courier', 'taxes', 'controls', 'settings', 'help'] as $module) {
    require __DIR__.'/modules/'.$module.'.php';
}

Route::get('/', fn () => redirect()->route('today'))->middleware('auth');
