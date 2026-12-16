<?php

use App\Http\Controllers\TodayController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::get('/danas', [TodayController::class, 'index'])->name('today');
});
