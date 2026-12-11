<?php

use App\Http\Controllers\Admin\TenantSwitchController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->prefix('superadmin/tenant-switch')->name('superadmin.tenant-switch.')->group(function () {
    Route::get('/options', [TenantSwitchController::class, 'options'])->name('options');
    Route::post('/', [TenantSwitchController::class, 'switch'])->name('switch');
    Route::post('/reset', [TenantSwitchController::class, 'reset'])->name('reset');
});
