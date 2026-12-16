<?php

use App\Http\Controllers\Api\V1\InterviewController;
use App\Http\Controllers\Api\V1\OnboardingController;
use App\Http\Controllers\Api\V1\RecruitmentController;
use Illuminate\Support\Facades\Route;

// Recruitment and onboarding. Included inside the authenticated group in api.php.

Route::prefix('recruitment')->group(function () {
    Route::controller(RecruitmentController::class)->group(function () {
        Route::get('summary', 'summary');
        Route::get('panel-options', 'panelOptions');
        Route::get('vacancies', 'vacancies');
        Route::post('vacancies', 'saveVacancy');
        Route::get('vacancies/{vacancy}', 'showVacancy');
        Route::put('vacancies/{vacancy}', 'saveVacancy');
        Route::patch('vacancies/{vacancy}/status', 'vacancyStatus');
        Route::post('vacancies/{vacancy}/applications', 'apply');
        Route::get('applications', 'applications');
        Route::get('applications/{application}', 'show');
        Route::patch('applications/{application}/status', 'move');
        Route::post('applications/{application}/interviews', 'schedule');
        Route::post('applications/{application}/hire', 'hire');
        Route::put('candidates/{candidate}', 'candidate');
        Route::delete('candidates/{candidate}', 'erase');
        Route::post('candidates/{candidate}/documents', 'uploadDocument')->middleware('throttle:30,1,candidate-upload');
        Route::get('candidates/{candidate}/documents/{document}/download', 'downloadDocument')->whereNumber('document');
        Route::delete('candidates/{candidate}/documents/{document}', 'deleteDocument')->whereNumber('document');
    });

    Route::controller(InterviewController::class)->group(function () {
        Route::get('interviews', 'mine');
        Route::get('interviews/{interview}', 'show');
        Route::patch('interviews/{interview}/status', 'status');
        Route::put('interviews/{interview}/feedback', 'feedback');
    });
});

Route::controller(OnboardingController::class)->group(function () {
    Route::get('onboarding/templates', 'templates');
    Route::post('onboarding/templates', 'saveTemplate');
    Route::put('onboarding/templates/{template}', 'saveTemplate');
    Route::get('onboarding/mine', 'mine');
    Route::get('onboarding/self', 'selfOptions');
    Route::post('onboarding/self', 'selfStart');
    Route::get('onboarding/tasks', 'myTasks');
    Route::patch('onboarding/tasks/{task}', 'updateTask');
    Route::get('onboarding', 'index');
    Route::post('onboarding', 'store');
    Route::get('onboarding/{onboarding}', 'show');
    Route::patch('onboarding/{onboarding}/cancel', 'cancel');
    Route::post('onboarding/{onboarding}/tasks', 'addTask');
    Route::get('employees/{employee}/equipment', 'equipment');
    Route::post('employees/{employee}/equipment', 'assignEquipment');
    Route::patch('equipment/{equipment}', 'returnEquipment');
});
