<?php

use App\Http\Controllers\PurchasingController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->prefix('nabavka')->name('purchasing.')->group(function () {
    Route::get('/', [PurchasingController::class, 'index'])->name('index');
    Route::post('/simulacija', [PurchasingController::class, 'save'])->name('save');
    Route::post('/narudzba/{order}/faktura', [PurchasingController::class, 'link'])->whereNumber('order')->name('link');
    Route::post('/narudzba/{order}/prijem', [PurchasingController::class, 'receipt'])->whereNumber('order')->name('receipt');
});
