<?php

use App\Http\Controllers\Admin\PreOrdenController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->prefix('pre-ordenes')->name('pre-ordenes.')->group(function () {
    Route::get('/', [PreOrdenController::class, 'index'])->name('index');
    Route::patch('/{draft}/status', [PreOrdenController::class, 'updateStatus'])->name('status');
    Route::patch('/{draft}', [PreOrdenController::class, 'update'])->name('update');
    Route::post('/{draft}/resolve-device', [PreOrdenController::class, 'resolveDevice'])->name('resolve-device');

    Route::post('/catalog/check', [PreOrdenController::class, 'checkCatalog'])->name('catalog.check');
    Route::post('/catalog/create-brand', [PreOrdenController::class, 'createBrand'])->name('catalog.create-brand');
    Route::post('/catalog/create-model', [PreOrdenController::class, 'createModel'])->name('catalog.create-model');
});
