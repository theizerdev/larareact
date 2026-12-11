<?php

use App\Http\Controllers\Admin\PreVentaController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->prefix('pre-ventas')->name('pre-ventas.')->group(function () {
    Route::get('/', [PreVentaController::class, 'index'])->name('index');
    Route::patch('/{draft}/status', [PreVentaController::class, 'updateStatus'])->name('status');
    Route::patch('/{draft}', [PreVentaController::class, 'update'])->name('update');
});
