<?php

use App\Http\Controllers\Api\V1\ErpPackageController;
use Illuminate\Support\Facades\Route;

// /api/v1: verzionisani API. Pristup uvijek određuje server (codex 7).
Route::prefix('v1')->name('api.v1.')->group(function () {
    // Prijem potpisanih ERP paketa od lokalnog konektora; autentikacija HMAC potpisom po izvoru, ne korisničkim tokenom.
    Route::post('erp/{source}/packages', [ErpPackageController::class, 'store'])->name('erp.packages.store');
});
