<?php

use App\Http\Controllers\CourierController;
use App\Http\Middleware\EnsureCourierEnabled;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', EnsureCourierEnabled::class])->prefix('kuriri')->name('courier.')->group(function () {
    Route::get('/', [CourierController::class, 'index'])->name('index');
    Route::post('/uvoz', [CourierController::class, 'import'])->name('import');
    Route::post('/posiljka/{shipment}', [CourierController::class, 'link'])->whereNumber('shipment')->name('link');
    Route::post('/uplate', [CourierController::class, 'matchPayments'])->name('payments');
});
