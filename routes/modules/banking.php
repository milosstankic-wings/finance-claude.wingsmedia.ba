<?php

use App\Http\Controllers\BankingController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->prefix('banke')->name('banking.')->group(function () {
    Route::get('/', [BankingController::class, 'index'])->name('index');
    Route::post('/uvoz', [BankingController::class, 'import'])->name('import');
    Route::get('/izvod/{statement}', [BankingController::class, 'statement'])->whereNumber('statement')->name('statement');
    Route::post('/izvod/{statement}/prihvati', [BankingController::class, 'accept'])->whereNumber('statement')->name('accept');
    Route::get('/racun/{account}', [BankingController::class, 'account'])->whereNumber('account')->name('account');
});
