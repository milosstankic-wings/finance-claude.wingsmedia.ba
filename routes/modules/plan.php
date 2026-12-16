<?php

use App\Http\Controllers\PlanController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->prefix('plan')->name('plan.')->group(function () {
    Route::get('/', [PlanController::class, 'index'])->name('index');
    Route::post('/odluka/{event}', [PlanController::class, 'decide'])->whereNumber('event')->name('decide');
});
