<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ApproverType;
use App\Enums\EmploymentType;
use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\LeaveBalance;
use App\Models\LeavePolicy;
use App\Models\LeaveType;
use App\Models\PublicHoliday;
use App\Models\SystemSetting;
use App\Services\AuditLogger;
use App\Services\Leave\LeaveCalendar;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Leave types, policies, holidays and the working week. */
class LeaveSetupController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly LeaveCalendar $calendar,
    ) {}

    public function types(): JsonResponse
    {
        return ApiResponse::success(LeaveType::orderBy('name')->get()->map(fn ($t) => $this->type($t)));
    }

    public function saveType(Request $request, ?LeaveType $leaveType = null): JsonResponse
    {
        $this->allow($request);

        if (is_string($request->input('code'))) {
            $request->merge(['code' => mb_strtoupper(trim($request->input('code')))]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('leave_types', 'name')->ignore($leaveType)],
            'code' => ['required', 'string', 'max:20', 'alpha_dash', Rule::unique('leave_types', 'code')->ignore($leaveType)],
            'description' => ['nullable', 'string', 'max:500'],
            'is_paid' => ['required', 'boolean'],
            'requires_attachment' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
        ]);

        $creating = $leaveType === null;
        $leaveType ??= new LeaveType;
        $leaveType->fill($data)->save();
        $this->audit->record('leave_type.saved', $leaveType, new: $data);

        return ApiResponse::success($this->type($leaveType),
            $creating ? 'Leave type created.' : 'Leave type updated.', $creating ? 201 : 200);
    }

    public function policies(Request $request): JsonResponse
    {
        abort_unless($request->user()->canAny([
            PermissionName::LeaveManage->value, PermissionName::LeaveViewAll->value,
        ]), 403);

        $policies = LeavePolicy::with('steps', 'leaveType')->orderBy('leave_type_id')->orderBy('effective_from')->get();

        return ApiResponse::success($policies->map(fn ($p) => $this->policy($p)));
    }

    public function savePolicy(Request $request, ?LeavePolicy $policy = null): JsonResponse
    {
        $this->allow($request);

        $data = $request->validate([
            'leave_type_id' => ['required', 'integer', 'exists:leave_types,id'],
            'employment_type' => ['nullable', Rule::enum(EmploymentType::class)],
            'gender' => ['nullable', 'string', 'max:30'],
            'days_per_year' => ['nullable', 'numeric', 'min:0', 'max:366'],
            'accrual_method' => ['required', Rule::in(['upfront', 'monthly'])],
            'prorate_first_year' => ['required', 'boolean'],
            'carry_over_max' => ['required', 'numeric', 'min:0', 'max:366'],
            'min_service_months' => ['required', 'integer', 'min:0', 'max:600'],
            'min_notice_days' => ['required', 'integer', 'min:0', 'max:365'],
            'max_consecutive_days' => ['nullable', 'integer', 'min:1', 'max:366'],
            'counts_non_working_days' => ['required', 'boolean'],
            'counts_holidays' => ['required', 'boolean'],
            'allows_half_days' => ['sometimes', 'boolean'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'steps' => ['required', 'array', 'min:1', 'max:3'],
            'steps.*' => ['required', 'distinct', Rule::enum(ApproverType::class)],
        ]);

        $creating = $policy === null;
        $policy ??= new LeavePolicy;

        $saved = DB::transaction(function () use ($policy, $data) {
            // Serialises policy changes for one leave type.
            LeaveType::whereKey($data['leave_type_id'])->lockForUpdate()->first();

            if (! empty($policy->id) && $policy->leave_type_id !== (int) $data['leave_type_id']) {
                throw ValidationException::withMessages(['leave_type_id' => ['The leave type of a policy cannot be changed.']]);
            }

            $this->ensureNoOverlap($policy, $data);
            $policy->fill(array_diff_key($data, ['steps' => true]))->save();

            $policy->steps()->delete();
            foreach (array_values($data['steps']) as $index => $type) {
                $policy->steps()->create(['sequence' => $index + 1, 'approver_type' => $type]);
            }

            $this->audit->record('leave_policy.saved', $policy, new: $data);

            return $policy;
        });

        return ApiResponse::success($this->policy($saved->load('steps', 'leaveType')),
            $creating ? 'Policy created.' : 'Policy updated.', $creating ? 201 : 200);
    }

    public function holidays(): JsonResponse
    {
        return ApiResponse::success(PublicHoliday::orderBy('date')->get()->map(fn ($h) => $this->holiday($h)));
    }

    public function saveHoliday(Request $request, ?PublicHoliday $holiday = null): JsonResponse
    {
        $this->allow($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'date' => ['required', 'date_format:Y-m-d', Rule::unique('public_holidays', 'date')->ignore($holiday)],
            'is_recurring' => ['required', 'boolean'],
        ]);

        $creating = $holiday === null;
        $holiday ??= new PublicHoliday;
        $holiday->fill($data)->save();
        $this->audit->record('holiday.saved', $holiday, new: $data);

        return ApiResponse::success($this->holiday($holiday),
            $creating ? 'Holiday added.' : 'Holiday updated.', $creating ? 201 : 200);
    }

    public function deleteHoliday(Request $request, PublicHoliday $holiday): JsonResponse
    {
        $this->allow($request);
        $this->audit->record('holiday.deleted', $holiday, old: ['name' => $holiday->name, 'date' => $holiday->date->format('Y-m-d')]);
        $holiday->delete();

        return ApiResponse::success(message: 'Holiday removed.');
    }

    public function settings(): JsonResponse
    {
        return ApiResponse::success($this->currentSettings());
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $this->allow($request);

        $data = $request->validate([
            'working_days' => ['required', 'array', 'min:1'],
            'working_days.*' => ['integer', 'between:1,7', 'distinct'],
            'year_start_month' => ['required', 'integer', 'between:1,12'],
        ]);

        $month = (int) $data['year_start_month'];

        if ($month !== $this->calendar->yearStartMonth() && LeaveBalance::query()->exists()) {
            throw ValidationException::withMessages([
                'year_start_month' => ['The leave year cannot be moved once balances exist.'],
            ]);
        }

        $days = array_map('intval', $data['working_days']);
        sort($days);
        $old = $this->currentSettings();
        SystemSetting::write('leave.working_days', $days);
        SystemSetting::write('leave.year_start_month', $month);
        $this->audit->record('leave_settings.saved', old: $old, new: $this->currentSettings());

        return ApiResponse::success($this->currentSettings(), 'Settings saved.');
    }

    private function currentSettings(): array
    {
        return [
            'working_days' => $this->calendar->workingDays(),
            'year_start_month' => $this->calendar->yearStartMonth(),
            'current_leave_year' => $this->calendar->yearOf($this->calendar->today()),
        ];
    }

    /** Two policies for the same people must not cover the same dates. */
    private function ensureNoOverlap(LeavePolicy $policy, array $data): void
    {
        $clash = LeavePolicy::query()
            ->where('leave_type_id', $data['leave_type_id'])
            ->when($policy->exists, fn ($q) => $q->whereKeyNot($policy->id))
            ->where('employment_type', $data['employment_type'] ?? null)
            ->where('gender', $data['gender'] ?? null)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $data['effective_from']))
            ->when($data['effective_to'] ?? null, fn ($q, $to) => $q->whereDate('effective_from', '<=', $to))
            ->exists();

        if ($clash) {
            throw ValidationException::withMessages([
                'effective_from' => ['Another policy for the same group already covers these dates. End it first.'],
            ]);
        }
    }

    private function allow(Request $request): void
    {
        abort_unless($request->user()->can(PermissionName::LeaveManage->value), 403);
    }

    private function type(LeaveType $t): array
    {
        return $t->only(['id', 'name', 'code', 'description', 'is_paid', 'requires_attachment', 'is_active']);
    }

    private function holiday(PublicHoliday $h): array
    {
        return ['id' => $h->id, 'name' => $h->name, 'date' => $h->date->format('Y-m-d'), 'is_recurring' => $h->is_recurring];
    }

    private function policy(LeavePolicy $p): array
    {
        return [
            ...$p->only([
                'id', 'leave_type_id', 'employment_type', 'gender', 'days_per_year', 'accrual_method',
                'prorate_first_year', 'carry_over_max', 'min_service_months', 'min_notice_days',
                'max_consecutive_days', 'counts_non_working_days', 'counts_holidays',
            ]),
            'leave_type' => $p->leaveType->name,
            'effective_from' => $p->effective_from->format('Y-m-d'),
            'effective_to' => $p->effective_to?->format('Y-m-d'),
            'steps' => $p->steps->map(fn ($s) => $s->approver_type->value)->values(),
        ];
    }
}
