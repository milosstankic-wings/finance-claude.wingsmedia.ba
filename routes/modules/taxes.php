<?php

use App\Http\Controllers\TaxesController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->prefix('porezi')->name('taxes.')->group(function () {
    Route::get('/', [TaxesController::class, 'index'])->name('index');
    Route::post('/{obligation}/potvrdi', [TaxesController::class, 'confirm'])->whereNumber('obligation')->name('confirm');
    Route::post('/{obligation}/placeno', [TaxesController::class, 'paid'])->whereNumber('obligation')->name('paid');
    Route::post('/pravilo', [TaxesController::class, 'rule'])->name('rule');
});
