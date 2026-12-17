<?php

use App\Http\Controllers\BankingController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->prefix('banke')->name('banking.')->group(function () {
    Route::get('/', [BankingController::class, 'index'])->name('index');
    Route::post('/uvoz', [BankingController::class, 'import'])->name('import');
    Route::get('/pazar', [\App\Http\Controllers\ShopTakingsController::class, 'index'])->name('takings');
    Route::get('/izvod/{statement}', [BankingController::class, 'statement'])->whereNumber('statement')->name('statement');
    Route::post('/izvod/{statement}/prihvati', [BankingController::class, 'accept'])->whereNumber('statement')->name('accept');
    Route::get('/racun/{account}', [BankingController::class, 'account'])->whereNumber('account')->name('account');
    Route::post('/transakcija/{transaction}/vrsta', [BankingController::class, 'setKind'])->whereNumber('transaction')->name('kind');
});

Route::middleware(['auth'])->prefix('banke/uparivanje')->name('banking.reconciliation')->group(function () {
    Route::get('/', [\App\Http\Controllers\ReconciliationController::class, 'index']);
    Route::post('/pokreni', [\App\Http\Controllers\ReconciliationController::class, 'run'])->name('.run');
    Route::post('/{transaction}/upari', [\App\Http\Controllers\ReconciliationController::class, 'apply'])->whereNumber('transaction')->name('.apply');
    Route::post('/{transaction}/zanemari', [\App\Http\Controllers\ReconciliationController::class, 'ignore'])->whereNumber('transaction')->name('.ignore');
});
