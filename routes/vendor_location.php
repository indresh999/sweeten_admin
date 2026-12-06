<?php

use App\Http\Controllers\Admin\VendorLocationController;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Middlewares\RoleMiddleware;

Route::middleware(['auth', RoleMiddleware::class . ':admin'])->group(function () {
    Route::get('/admin/vendors/{vendor}/location', [VendorLocationController::class, 'edit'])
        ->whereNumber('vendor')->name('admin.vendors.location.edit');
    Route::put('/admin/vendors/{vendor}/location', [VendorLocationController::class, 'update'])
        ->whereNumber('vendor')->name('admin.vendors.location.update');
});
