<?php

use App\Http\Controllers\Api\V1\CaseController;
use App\Http\Controllers\Api\V1\TrainingController;
use Illuminate\Support\Facades\Route;

// Training records and disciplinary and grievance cases. Included inside the authenticated group in api.php.

Route::controller(TrainingController::class)->prefix('training-records')->group(function () {
    Route::get('/', 'index');
    // POST because the body may carry a file.
    Route::post('/', 'store')->middleware('throttle:30,1,training-save');
    Route::post('{record}', 'update')->whereNumber('record')->middleware('throttle:30,1,training-save');
    Route::delete('{record}', 'destroy')->whereNumber('record');
    Route::post('{record}/verify', 'verify')->whereNumber('record');
    Route::post('{record}/reject', 'reject')->whereNumber('record');
    Route::get('{record}/certificate', 'certificate')->whereNumber('record');
});

Route::controller(CaseController::class)->prefix('cases')->group(function () {
    Route::get('/', 'index');
    Route::post('/', 'store');
    Route::post('reports', 'report')->middleware('throttle:10,1,case-report');

    Route::prefix('{employeeCase}')->group(function () {
        Route::get('/', 'show');
        Route::post('open', 'open');
        Route::post('dismiss', 'dismiss');
        Route::post('notice', 'notice');
        Route::post('hearing', 'hearing');
        Route::post('decision', 'decide');
        Route::post('appeal', 'appeal');
        Route::post('appeal-decision', 'appealDecision');
        Route::post('close', 'close');
        Route::post('entries', 'entry')->middleware('throttle:30,1,case-entry');
        Route::get('entries/{entry}/attachment', 'attachment')->whereNumber('entry');
    });
});
