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
});
