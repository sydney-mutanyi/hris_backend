<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BrandingController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DepartmentController;
use App\Http\Controllers\Api\V1\DocumentController;
use App\Http\Controllers\Api\V1\EmployeeAccountController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\EmployeeImportController;
use App\Http\Controllers\Api\V1\LeaveBalanceController;
use App\Http\Controllers\Api\V1\LeaveController;
use App\Http\Controllers\Api\V1\LeaveSetupController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OffboardingController;
use App\Http\Controllers\Api\V1\PasswordController;
use App\Http\Controllers\Api\V1\ProfileChangeController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\RecordExportController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\WorkQueueController;
use Illuminate\Support\Facades\Route;

// All paths are prefixed with /api/v1.

// Name, colours and logo, needed before anyone has signed in.
Route::controller(BrandingController::class)->middleware('throttle:240,1,branding')->group(function () {
    Route::get('branding', 'show');
    Route::get('branding/logo', 'logo');
});

Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('forgot-password', [PasswordController::class, 'forgot'])->middleware('throttle:password-email');
    Route::post('reset-password', [PasswordController::class, 'reset'])->middleware('throttle:password-email');
});

Route::middleware(['auth:sanctum', 'active', 'throttle:api'])->group(function () {
    Route::prefix('auth')->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
        Route::put('password', [PasswordController::class, 'change'])->middleware('throttle:6,1,password-change');
        Route::put('profile', [ProfileController::class, 'update']);
    });

    Route::get('dashboard', DashboardController::class);
    Route::get('work-queue', WorkQueueController::class);

    // POST because the body may carry a file.
    Route::post('system-settings/branding', [BrandingController::class, 'update'])->middleware('throttle:20,1,branding-save');

    Route::get('users', [UserController::class, 'index']);
    Route::post('users', [UserController::class, 'store']);

    Route::prefix('users/{user}')->whereNumber('user')->group(function () {
        Route::get('/', [UserController::class, 'show']);
        Route::put('/', [UserController::class, 'update']);
        Route::patch('status', [UserController::class, 'updateStatus']);
        Route::put('roles', [UserController::class, 'assignRoles']);
        Route::post('invitation', [UserController::class, 'invite'])->middleware('throttle:10,1,invitation');
        Route::post('password-reset', [UserController::class, 'resetPassword'])->middleware('throttle:30,1,user-password-reset');
    });

    Route::controller(DepartmentController::class)->group(function () {
        Route::get('departments', 'index');
        Route::post('departments', 'store');
        Route::put('departments/{department}', 'update')->whereNumber('department');
        Route::patch('departments/{department}/status', 'updateStatus')->whereNumber('department');
        Route::get('designations', 'designations');
        Route::post('designations', 'storeDesignation');
        Route::put('designations/{designation}', 'updateDesignation')->whereNumber('designation');
    });

    Route::get('employee-lookups', [EmployeeController::class, 'lookups']);
    Route::get('me/employee', [EmployeeController::class, 'mine']);
    Route::get('employees', [EmployeeController::class, 'index']);
    Route::post('employees', [EmployeeController::class, 'store']);
    Route::get('employees/options', [EmployeeController::class, 'options']);
    Route::get('employee-imports/template', [EmployeeImportController::class, 'template']);
    Route::post('employee-imports', [EmployeeImportController::class, 'store'])->middleware('throttle:20,1,employee-imports');
    Route::get('employee-accounts/missing', [EmployeeAccountController::class, 'missing']);
    Route::post('employee-accounts', [EmployeeAccountController::class, 'store'])->middleware('throttle:10,1,employee-accounts');

    Route::prefix('employees/{employee}')->group(function () {
        Route::controller(EmployeeController::class)->group(function () {
            Route::get('/', 'show');
            Route::put('/', 'update');
            Route::delete('/', 'destroy');
            Route::post('restore', 'restore');
            Route::patch('status', 'changeStatus');
            Route::get('manager-impact', 'managerImpact');
            Route::patch('manager', 'changeManager');
            Route::get('history', 'history');
            Route::put('contacts', 'updateContacts');
            Route::post('account', 'linkAccount')->middleware('throttle:20,1,employee-account');
            Route::patch('account', 'changeAccountEmail')->middleware('throttle:20,1,employee-account-email');
            Route::delete('account', 'unlinkAccount');
            Route::patch('account/status', 'changeAccountStatus');
            Route::post('account/password', 'resetAccountPassword')->middleware('throttle:30,1,employee-password-reset');
            Route::get('lifecycle', 'lifecycle');
            Route::post('invitation', 'invite')->middleware('throttle:10,1,employee-invitation');
        });

        Route::controller(ProfileChangeController::class)->group(function () {
            Route::get('change-requests', 'forEmployee');
            Route::post('change-requests', 'store')->middleware('throttle:10,1,profile-change');
        });

        Route::controller(DocumentController::class)->group(function () {
            Route::get('documents', 'index');
            Route::post('documents', 'store')->middleware('throttle:30,1,document-upload');
            Route::get('documents/{document}/download', 'download')->whereNumber('document');
            Route::delete('documents/{document}', 'destroy')->whereNumber('document');
            Route::post('documents/{document}/review', 'review')->whereNumber('document');
        });
    });

    Route::controller(ProfileChangeController::class)->group(function () {
        Route::get('profile-changes', 'index');
        Route::post('profile-changes/{profileChange}/approve', 'approve');
        Route::post('profile-changes/{profileChange}/reject', 'reject');
        Route::post('profile-changes/{profileChange}/withdraw', 'withdraw');
    });

    Route::controller(OffboardingController::class)->group(function () {
        Route::get('offboarding', 'index');
        Route::post('offboarding', 'store');
        Route::get('offboarding/mine', 'mine');
        Route::post('offboarding/resign', 'resign')->middleware('throttle:5,1,resign');
        Route::prefix('offboarding/{offboarding}')->group(function () {
            Route::get('/', 'show');
            Route::put('/', 'update');
            Route::patch('tasks/{offboardingTask}', 'updateTask')->whereNumber('offboardingTask');
            Route::put('interview', 'interview');
            Route::post('complete', 'complete');
            Route::post('cancel', 'cancel');
        });
    });

    Route::controller(DocumentController::class)->group(function () {
        Route::get('document-categories', 'categories');
        Route::post('document-categories', 'storeCategory');
        Route::put('document-categories/{category}', 'updateCategory')->whereNumber('category');
    });

    Route::controller(LeaveSetupController::class)->group(function () {
        Route::get('leave-types', 'types');
        Route::post('leave-types', 'saveType');
        Route::put('leave-types/{leaveType}', 'saveType')->whereNumber('leaveType');
        Route::get('leave-policies', 'policies');
        Route::post('leave-policies', 'savePolicy');
        Route::put('leave-policies/{policy}', 'savePolicy')->whereNumber('policy');
        Route::get('public-holidays', 'holidays');
        Route::post('public-holidays', 'saveHoliday');
        Route::put('public-holidays/{holiday}', 'saveHoliday')->whereNumber('holiday');
        Route::delete('public-holidays/{holiday}', 'deleteHoliday')->whereNumber('holiday');
        Route::get('leave-settings', 'settings');
        Route::put('leave-settings', 'saveSettings');
    });

    Route::controller(LeaveBalanceController::class)->group(function () {
        Route::get('leave-balances', 'index');
        Route::post('leave-balances/adjustments', 'adjust');
        Route::get('leave-balances/{balance}/transactions', 'transactions')->whereNumber('balance');
        Route::get('leave-reports/balances', 'report');
        Route::get('leave-reports/summary', 'summary');
    });

    Route::controller(LeaveController::class)->group(function () {
        Route::get('leaves', 'index');
        Route::post('leaves', 'store')->middleware('throttle:30,1,leave-save');
        Route::get('leaves/pending-count', 'pendingCount');
        Route::post('leaves/preview', 'preview');

        Route::prefix('leaves/{leave}')->group(function () {
            Route::get('/', 'show');
            // POST because the body may carry a file.
            Route::post('/', 'update')->middleware('throttle:30,1,leave-update');
            Route::delete('/', 'destroy');
            Route::post('submit', 'submit');
            Route::post('approve', 'approve');
            Route::post('reject', 'reject');
            Route::post('cancel', 'cancel');
            Route::post('recall', 'recall');
            Route::post('amend', 'amend')->middleware('throttle:30,1,leave-amend');
            Route::get('attachment', 'attachment');
        });
    });

    Route::controller(NotificationController::class)->group(function () {
        Route::get('notifications', 'index');
        Route::get('notifications/unread-count', 'unreadCount');
        Route::post('notifications/read-all', 'markAllRead');
        Route::post('notifications/{notification}/read', 'markRead')->whereUuid('notification');
    });

    require __DIR__.'/recruitment.php';
    require __DIR__.'/communication.php';
    require __DIR__.'/contracts.php';
    require __DIR__.'/performance.php';
    require __DIR__.'/people.php';
    require __DIR__.'/assets.php';

    Route::controller(ReportController::class)->group(function () {
        Route::get('reports', 'index');
        Route::get('reports/{report}', 'show');
        Route::get('reports/{report}/export', 'export')->middleware('throttle:20,1,report-export');
        Route::get('audit-logs', 'auditLogs');
        Route::get('audit-logs/actions', 'auditActions');
    });

    // A person's own documents, or anyone's within reach for those who may export.
    Route::controller(RecordExportController::class)->middleware('throttle:20,1,record-export')->group(function () {
        Route::get('employees/{employee}/exports/employment-record', 'employment');
        Route::get('employees/{employee}/exports/leave-statement', 'leave');
        Route::get('performance/reviews/{review}/export', 'appraisal');
        Route::get('leaves/{leave}/export', 'leaveApplication');
    });

    Route::get('roles', [RoleController::class, 'index']);
    Route::put('roles/{role}/permissions', [RoleController::class, 'updatePermissions'])->whereNumber('role');
    Route::get('permissions', [RoleController::class, 'permissions']);
});
