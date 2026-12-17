<?php

use App\Http\Controllers\RecurringCostsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->prefix('fiksni-troskovi')->name('recurring.')->group(function () {
    Route::get('/', [RecurringCostsController::class, 'index'])->name('index');
    Route::post('/', [RecurringCostsController::class, 'store'])->name('store');
    Route::post('/prijedlozi/odbaci', [RecurringCostsController::class, 'dismissSuggestion'])->name('suggestions.dismiss');
    Route::post('/{cost}/iznos', [RecurringCostsController::class, 'amountChange'])->whereNumber('cost')->name('amount');
    Route::post('/{cost}/zavrsi', [RecurringCostsController::class, 'end'])->whereNumber('cost')->name('end');
    Route::post('/dospijece/{event}/placeno', [RecurringCostsController::class, 'paid'])->whereNumber('event')->name('paid');
    Route::post('/dospijece/{event}/vrati', [RecurringCostsController::class, 'undo'])->whereNumber('event')->name('undo');
});
