<?php

use App\Http\Controllers\Api\V1\AssetController;
use Illuminate\Support\Facades\Route;

// The asset register. Included inside the authenticated group in api.php.

Route::controller(AssetController::class)->prefix('assets')->group(function () {
    Route::get('/', 'index');
    Route::get('lookups', 'lookups');
    Route::get('summary', 'summary');
    Route::post('/', 'store')->middleware('throttle:60,1,asset-save');

    Route::prefix('{asset}')->whereNumber('asset')->group(function () {
        Route::get('/', 'show');
        Route::put('/', 'update');
        Route::post('assign', 'assign');
        Route::post('return', 'receive');
        Route::post('status', 'status');
    });
});
