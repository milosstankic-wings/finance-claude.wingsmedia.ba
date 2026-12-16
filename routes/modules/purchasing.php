<?php

use App\Http\Controllers\PurchasingController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->prefix('nabavka')->name('purchasing.')->group(function () {
    Route::get('/', [PurchasingController::class, 'index'])->name('index');
    Route::post('/simulacija', [PurchasingController::class, 'save'])->name('save');
    Route::post('/narudzba/{order}/faktura', [PurchasingController::class, 'link'])->whereNumber('order')->name('link');
    Route::post('/narudzba/{order}/prijem', [PurchasingController::class, 'receipt'])->whereNumber('order')->name('receipt');
    Route::post('/narudzba/{order}/stavka', [PurchasingController::class, 'addLine'])->whereNumber('order')->name('lines.add');
    Route::post('/narudzba/{order}/stavke', [PurchasingController::class, 'importLines'])->whereNumber('order')->name('lines.import');
    Route::post('/stavka/{line}/kolicina', [PurchasingController::class, 'lineQuantity'])->whereNumber('line')->name('lines.quantity');
});
