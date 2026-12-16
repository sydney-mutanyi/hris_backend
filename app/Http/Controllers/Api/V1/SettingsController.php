<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\NotificationDelivery;
use App\Models\NotificationPreference;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Contracts\EmployerDetails;
use App\Services\ExpiryService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Notification choices, system settings and email delivery results. */
class SettingsController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ExpiryService $expiry,
    ) {}

    public function preferences(Request $request): JsonResponse
    {
        $chosen = NotificationPreference::where('user_id', $request->user()->id)->pluck('email', 'category');

        return ApiResponse::success(collect(NotificationPreference::CATEGORIES)
            ->map(fn (string $label, string $category) => [
                'category' => $category, 'label' => $label, 'email' => (bool) ($chosen[$category] ?? true),
            ])->values());
    }

    public function savePreferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'preferences' => ['required', 'array', 'min:1'],
            'preferences.*.category' => ['required', 'distinct',
                Rule::in(array_keys(NotificationPreference::CATEGORIES))],
            'preferences.*.email' => ['required', 'boolean'],
        ]);

        foreach ($data['preferences'] as $choice) {
            NotificationPreference::updateOrCreate(
                ['user_id' => $request->user()->id, 'category' => $choice['category']],
                ['email' => $choice['email']],
            );
        }

        return ApiResponse::success(message: 'Preferences saved.');
    }

    public function settings(): JsonResponse
    {
        $this->permit(PermissionName::SettingsManage);

        return ApiResponse::success(['expiry_alert_days' => $this->expiry->warningDays()]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $this->permit(PermissionName::SettingsManage);
        $data = $request->validate([
            'expiry_alert_days' => ['required', 'array', 'min:1', 'max:5'],
            'expiry_alert_days.*' => ['integer', 'between:1,365', 'distinct'],
        ]);
        $days = array_map('intval', $data['expiry_alert_days']);
        rsort($days);
        $old = $this->expiry->warningDays();
        SystemSetting::write('expiry.alert_days', $days);
        $this->audit->record('settings.saved', old: ['expiry_alert_days' => $old], new: ['expiry_alert_days' => $days]);

        return ApiResponse::success(['expiry_alert_days' => $days], 'Settings saved.');
    }

    public function employer(EmployerDetails $employer): JsonResponse
    {
        $this->permit(PermissionName::SettingsManage);

        return ApiResponse::success($employer->current());
    }

    public function saveEmployer(Request $request, EmployerDetails $employer): JsonResponse
    {
        $this->permit(PermissionName::SettingsManage);
        $data = $request->validate([
            'legal_name' => ['required', 'string', 'max:150'],
            'postal_address' => ['nullable', 'string', 'max:300'],
            'physical_address' => ['nullable', 'string', 'max:300'],
            'registration_number' => ['nullable', 'string', 'max:50'],
            'signatory_name' => ['required', 'string', 'max:150'],
            'signatory_title' => ['required', 'string', 'max:150'],
        ]);
        $change = $employer->save($data);
        $this->audit->record('settings.employer_saved', old: $change['old'], new: $change['new']);

        return ApiResponse::success($change['new'], 'Employer details saved.');
    }

    public function deliveries(Request $request): JsonResponse
    {
        $this->permit(PermissionName::SettingsManage);
        $filters = $request->validate(['status' => ['nullable', Rule::in(['queued', 'sent', 'failed'])]]);

        $page = NotificationDelivery::query()
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->latest('id')->paginate(20);
        $names = User::whereIn('id', collect($page->items())->pluck('user_id'))->pluck('email', 'id');

        return ApiResponse::page($page, fn (NotificationDelivery $d) => [
            'id' => $d->id, 'recipient' => $names[$d->user_id] ?? null, 'channel' => $d->channel,
            'status' => $d->status, 'error' => $d->error,
            'created_at' => $d->created_at->toIso8601String(), 'sent_at' => $d->sent_at?->toIso8601String(),
        ]);
    }
}
