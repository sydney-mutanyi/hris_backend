<?php

use App\Http\Controllers\Api\V1\PerformanceReviewController;
use App\Http\Controllers\Api\V1\PerformanceSetupController;
use Illuminate\Support\Facades\Route;

// Performance management. Included inside the authenticated group in api.php.

Route::prefix('performance')->group(function () {
    Route::controller(PerformanceSetupController::class)->group(function () {
        Route::get('scale', 'scale');
        Route::put('scale', 'saveScale');
        Route::get('cycles', 'cycles');
        Route::post('cycles', 'storeCycle');

        Route::prefix('cycles/{cycle}')->group(function () {
            Route::get('/', 'showCycle');
            Route::put('/', 'updateCycle');
            Route::delete('/', 'destroyCycle');
            Route::post('open', 'openCycle');
            Route::post('close', 'closeCycle');
            Route::post('reviews', 'addReview');
            Route::post('targets', 'storeTarget');
        });

        Route::get('targets', 'targets');
        Route::put('targets/{target}', 'updateTarget')->whereNumber('target');
        Route::delete('targets/{target}', 'destroyTarget')->whereNumber('target');
    });

    Route::controller(PerformanceReviewController::class)->group(function () {
        Route::get('reviews', 'index');

        Route::prefix('reviews/{review}')->group(function () {
            Route::get('/', 'show');
            Route::put('objectives', 'objectives');
            Route::post('release', 'release');
            Route::post('assessment', 'assess');
            Route::post('return', 'sendBack');
            Route::post('skip-self', 'skipSelf');
            Route::post('cancel', 'cancel');
        });
    });
});
