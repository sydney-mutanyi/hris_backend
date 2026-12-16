<?php

use App\Http\Controllers\Api\V1\AnnouncementController;
use App\Http\Controllers\Api\V1\HrRequestController;
use App\Http\Controllers\Api\V1\SettingsController;
use Illuminate\Support\Facades\Route;

// HR requests, announcements and settings. Included inside the authenticated group in api.php.

Route::controller(HrRequestController::class)->prefix('hr-requests')->group(function () {
    Route::get('/', 'index');
    Route::post('/', 'store')->middleware('throttle:20,1,hr-request');
    Route::get('{hrRequest}', 'show');
    Route::patch('{hrRequest}/status', 'status');
    Route::post('{hrRequest}/cancel', 'cancel');
    Route::post('{hrRequest}/comments', 'comment')->middleware('throttle:30,1,hr-comment');
    Route::post('{hrRequest}/response', 'respond');
    Route::get('{hrRequest}/documents/{which}', 'download')
        ->whereIn('which', ['attachment', 'response']);
});

Route::controller(AnnouncementController::class)->prefix('announcements')->group(function () {
    Route::get('/', 'index');
    Route::post('/', 'save');
    Route::put('{announcement}', 'save');
    Route::post('{announcement}/publish', 'publish');
    Route::delete('{announcement}', 'destroy');
});

Route::controller(SettingsController::class)->group(function () {
    Route::get('notification-preferences', 'preferences');
    Route::put('notification-preferences', 'savePreferences');
    Route::get('system-settings', 'settings');
    Route::put('system-settings', 'saveSettings');
    Route::get('system-settings/employer', 'employer');
    Route::put('system-settings/employer', 'saveEmployer');
    Route::get('notification-deliveries', 'deliveries');
});
