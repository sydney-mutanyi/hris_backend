<?php

use App\Http\Controllers\Api\V1\ContractController;
use App\Http\Controllers\Api\V1\ContractTemplateController;
use App\Http\Controllers\Api\V1\ContractWordingController;
use Illuminate\Support\Facades\Route;

// Employment contracts. Included inside the authenticated group in api.php.

Route::controller(ContractController::class)->group(function () {
    Route::get('contracts', 'index');
    Route::get('contracts/summary', 'summary');
    Route::post('employees/{employee}/contracts', 'store');

    Route::prefix('contracts/{contract}')->group(function () {
        Route::get('/', 'show');
        Route::put('/', 'update');
        Route::delete('/', 'destroy');
        Route::post('activate', 'activate');
        Route::post('recommendation', 'recommend');
        Route::post('decision', 'decide');
        Route::post('end', 'end');
    });
});

Route::controller(ContractWordingController::class)->prefix('contracts/{contract}/wording')->group(function () {
    Route::get('/', 'show');
    Route::get('options', 'options');
    Route::get('pdf', 'pdf');
    Route::get('copies/{copy}', 'copy')->whereNumber('copy');
    Route::get('copies/{copy}/pdf', 'copyPdf')->whereNumber('copy');
    Route::put('/', 'save');
    Route::delete('/', 'destroy');
    Route::post('approval', 'approve');
    Route::post('return', 'sendBack');
    Route::post('issue', 'issue');
    Route::post('withdrawal', 'withdraw');
});

Route::controller(ContractTemplateController::class)->prefix('contract-templates')->group(function () {
    Route::get('/', 'index');
    Route::post('/', 'store');
    Route::get('fields', 'fields');

    Route::prefix('{contractTemplate}')->group(function () {
        Route::get('/', 'show');
        Route::put('/', 'update');
        Route::delete('/', 'destroy');
        Route::post('versions', 'startVersion');
        Route::delete('versions', 'discardVersion');
        Route::post('submission', 'submit');
        Route::post('approval', 'approve');
        Route::post('return', 'sendBack');
        Route::patch('retirement', 'retire');
    });
});
