<?php

use App\Http\Controllers\InvoicesController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->prefix('obaveze')->name('invoices.')->group(function () {
    Route::get('/', [InvoicesController::class, 'index'])->name('index');
    Route::get('/{invoice}', [InvoicesController::class, 'show'])->whereNumber('invoice')->name('show');
    Route::post('/{invoice}/provjeri', [InvoicesController::class, 'verify'])->whereNumber('invoice')->name('verify');
    Route::post('/{invoice}/na-odobrenje', [InvoicesController::class, 'submit'])->whereNumber('invoice')->name('submit');
    Route::post('/{invoice}/odobri', [InvoicesController::class, 'approve'])->whereNumber('invoice')->name('approve');
    Route::post('/{invoice}/odbij', [InvoicesController::class, 'reject'])->whereNumber('invoice')->name('reject');
    Route::post('/{invoice}/storniraj', [InvoicesController::class, 'cancelGone'])->whereNumber('invoice')->name('cancel');
});

Route::middleware(['auth'])->prefix('obaveze/racuni-partnera')->name('invoices.partner-accounts')->group(function () {
    Route::get('/', [\App\Http\Controllers\PartnerAccountsController::class, 'index']);
    Route::post('/', [\App\Http\Controllers\PartnerAccountsController::class, 'store'])->name('.store');
    Route::post('/{account}/potvrdi', [\App\Http\Controllers\PartnerAccountsController::class, 'verify'])->whereNumber('account')->name('.verify');
    Route::post('/{account}/odbij', [\App\Http\Controllers\PartnerAccountsController::class, 'reject'])->whereNumber('account')->name('.reject');
    Route::post('/{account}/povuci', [\App\Http\Controllers\PartnerAccountsController::class, 'retire'])->whereNumber('account')->name('.retire');
});
