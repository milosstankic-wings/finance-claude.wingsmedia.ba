<?php

use App\Http\Controllers\ControlsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->get('/kontrole', [ControlsController::class, 'index'])->name('controls.index');
