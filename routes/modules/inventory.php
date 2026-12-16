<?php

use App\Http\Controllers\InventoryController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->prefix('zalihe')->name('inventory.')->group(function () {
    Route::get('/', [InventoryController::class, 'index'])->name('index');
    Route::post('/uvoz', [InventoryController::class, 'import'])->name('import');
    Route::post('/mapiranje/{alias}', [InventoryController::class, 'map'])->whereNumber('alias')->name('map');
});
