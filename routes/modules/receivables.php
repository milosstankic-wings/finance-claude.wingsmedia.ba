<?php

use App\Http\Controllers\ReceivablesController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->prefix('naplata')->name('receivables.')->group(function () {
    Route::get('/', [ReceivablesController::class, 'index'])->name('index');
    Route::post('/{invoice}/obecanje', [ReceivablesController::class, 'promise'])->whereNumber('invoice')->name('promise');
    Route::post('/kupac/{partner}/limit', [ReceivablesController::class, 'limit'])->whereNumber('partner')->name('limit');
});
