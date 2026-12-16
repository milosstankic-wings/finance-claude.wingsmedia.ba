<?php

use App\Http\Controllers\DocumentsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->prefix('fakture')->name('documents.')->group(function () {
    Route::get('/', [DocumentsController::class, 'index'])->name('index');
    Route::post('/', [DocumentsController::class, 'store'])->name('store');
    Route::get('/{document}', [DocumentsController::class, 'show'])->whereNumber('document')->name('show');
    Route::get('/{document}/original', [DocumentsController::class, 'original'])->whereNumber('document')->name('original');
    Route::post('/{document}/potvrdi', [DocumentsController::class, 'confirm'])->whereNumber('document')->name('confirm');
    Route::post('/{document}/odbij', [DocumentsController::class, 'reject'])->whereNumber('document')->name('reject');
});
