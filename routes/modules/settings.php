<?php

use App\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::get('/postavke', [SettingsController::class, 'index'])->name('settings.index');
    Route::post('/postavke/korisnici', [SettingsController::class, 'storeUser'])->name('settings.users.store');
    Route::post('/postavke', [SettingsController::class, 'update'])->name('settings.update');
});
