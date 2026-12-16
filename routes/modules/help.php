<?php

use App\Http\Controllers\HelpController;
use Illuminate\Support\Facades\Route;

Route::get('/uputstvo', [HelpController::class, 'index'])->middleware('auth')->name('help.index');
