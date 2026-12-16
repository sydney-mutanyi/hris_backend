<?php

namespace App\Providers;

use App\Models\HrRequest;
use App\Models\Announcement;
use App\Models\Candidate;
use App\Models\Contract;
use App\Models\ContractTemplate;
use App\Models\Employee;
use App\Models\EmployeeCase;
use App\Models\Equipment;
use App\Models\Interview;
use App\Models\JobApplication;
use App\Models\JobVacancy;
use App\Models\LeaveApplication;
use App\Models\LeaveBalance;
use App\Models\LeavePolicy;
use App\Models\LeaveType;
use App\Models\NotificationDelivery;
use App\Models\Offboarding;
use App\Models\OffboardingTask;
use App\Models\Onboarding;
use App\Models\OnboardingTask;
use App\Models\OnboardingTemplate;
use App\Models\PerformanceCycle;
use App\Models\PerformanceReview;
use App\Models\PerformanceTarget;
use App\Models\ProfileChangeRequest;
use App\Models\PublicHoliday;
use App\Models\Role;
use App\Notifications\AppNotification;
use App\Policies\RolePolicy;
use App\Services\Branding;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Blocks migrate:fresh, db:wipe and similar outside the test database.
        DB::prohibitDestructiveCommands(! $this->app->runningUnitTests());

        Model::shouldBeStrict(! $this->app->isProduction());

        Password::defaults(fn () => Password::min(10)->letters()->mixedCase()->numbers());

        Gate::policy(Role::class, RolePolicy::class);

        // Records outside the viewer's scope are reported as missing, never as forbidden.
        // Pages are addressed by reference (see HasReference); plain ids still work.
        Route::pattern('employee', '[A-Za-z0-9~\-]+');
        foreach (['leave', 'hrRequest', 'vacancy', 'application', 'interview', 'onboarding', 'offboarding', 'profileChange', 'contract', 'contractTemplate', 'review', 'cycle', 'employeeCase'] as $name) {
            Route::pattern($name, '[0-9]+|[A-Za-z]{2,3}-[0-9]{4}-[0-9]+');
        }

        Route::bind('employee', fn (string $value) => Employee::withTrashed()
            ->visibleTo(request()->user())
            ->whereReference($value)
            ->firstOrFail());

        // Applications outside the viewer's scope are reported as missing.
        Route::bind('leave', fn (string $value) => LeaveApplication::query()
            ->visibleTo(request()->user())
            ->findOrFail(LeaveApplication::idFromReference($value)));
        Route::model('leaveType', LeaveType::class);
        Route::bind('vacancy', fn (string $value) => JobVacancy::findOrFail(JobVacancy::idFromReference($value)));
        Route::bind('application', fn (string $value) => JobApplication::findOrFail(JobApplication::idFromReference($value)));
        Route::model('candidate', Candidate::class);
        // The controller looks the request up itself, within what the viewer may see.
        Route::bind('hrRequest', fn (string $value) => HrRequest::idFromReference($value));
        Route::bind('employeeCase', fn (string $value) => EmployeeCase::idFromReference($value));
        Route::bind('interview', fn (string $value) => Interview::findOrFail(Interview::idFromReference($value)));
        Route::model('template', OnboardingTemplate::class);
        Route::bind('onboarding', fn (string $value) => Onboarding::findOrFail(Onboarding::idFromReference($value)));
        Route::model('task', OnboardingTask::class);
        Route::bind('offboarding', fn (string $value) => Offboarding::query()->visibleTo(request()->user())
            ->findOrFail(Offboarding::idFromReference($value)));
        Route::model('offboardingTask', OffboardingTask::class);
        Route::bind('profileChange', fn (string $value) => ProfileChangeRequest::with('employee')
            ->findOrFail(ProfileChangeRequest::idFromReference($value)));
        Route::model('equipment', Equipment::class);
        Route::model('announcement', Announcement::class);
        Route::model('policy', LeavePolicy::class);
        Route::model('holiday', PublicHoliday::class);
        Route::model('balance', LeaveBalance::class);

        // Email is headed and signed with the firm's name as set under System settings.
        Event::listen(NotificationSending::class, function (NotificationSending $event) {
            if ($event->channel !== 'mail') {
                return null;
            }

            // Demo accounts on a server have no mailbox, and bounces harm the sender's reputation.
            if (app()->isProduction() && str_ends_with((string) ($event->notifiable->email ?? ''), '@demo.test')) {
                return false;
            }

            config(['app.name' => app(Branding::class)->name()]);

            return null;
        });

        // Records that the mail server accepted a message.
        Event::listen(NotificationSent::class, function (NotificationSent $event) {
            if ($event->channel === 'mail' && $event->notification instanceof AppNotification) {
                NotificationDelivery::query()
                    ->where(['notification_id' => $event->notification->id, 'channel' => 'mail'])
                    ->update(['status' => 'sent', 'sent_at' => now(), 'error' => null]);
            }
        });

        // Contracts outside the viewer's scope are reported as missing.
        Route::bind('contract', fn (string $value) => Contract::query()
            ->visibleTo(request()->user())
            ->findOrFail(Contract::idFromReference($value)));

        Route::bind('contractTemplate', fn (string $value) => ContractTemplate::findOrFail(
            ContractTemplate::idFromReference($value)));

        Route::bind('cycle',fn (string $value) => PerformanceCycle::findOrFail(PerformanceCycle::idFromReference($value)));
        Route::model('target', PerformanceTarget::class);

        // Reviews outside the viewer's scope are reported as missing.
        Route::bind('review', fn (string $value) => PerformanceReview::query()
            ->visibleTo(request()->user())
            ->findOrFail(PerformanceReview::idFromReference($value)));

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by('login:'.Str::lower($request->string('email')->toString()).'|'.$request->ip()),
            Limit::perMinute(30)->by('login-ip:'.$request->ip()),
        ]);

        RateLimiter::for('password-email', fn (Request $request) => Limit::perMinute(5)->by('pw:'.$request->ip()));

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(240)
            ->by($request->user()?->id ?: $request->ip()));
    }
}
