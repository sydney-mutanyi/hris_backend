<?php

namespace App\Http\Resources;

use App\Enums\PermissionName;
use App\Models\Employee;
use App\Models\EmployeeCase;
use App\Services\EmployeeLifecycle;
use Illuminate\Http\Request;

/** @mixin Employee */
class EmployeeResource extends EmployeeListResource
{
    public function toArray(Request $request): array
    {
        $actor = $request->user();
        $can = fn (string $ability) => $actor->can($ability, $this->resource);
        $own = $this->resource->isOwnedBy($actor);
        $seesAccount = $own || $can('manageAccount');

        $data = [
            ...parent::toArray($request),
            'first_name' => $this->first_name,
            'middle_name' => $this->middle_name,
            'last_name' => $this->last_name,
            'contract_start_on' => $this->contract_start_on?->format('Y-m-d'),
            'contract_end_on' => $this->contract_end_on?->format('Y-m-d'),
            'probation_status' => $this->probation_status->value,
            'probation_label' => $this->probation_status->label(),
            'probation_end_on' => $this->probation_end_on?->format('Y-m-d'),
            'work_location' => $this->work_location,
            'account' => $seesAccount && $this->user
                ? [
                    'email' => $this->user->email,
                    'sign_in' => $this->user->email ?? $this->employee_number,
                    'is_active' => $this->user->is_active,
                    'state' => app(EmployeeLifecycle::class)->accountState($this->user),
                ]
                : null,
            // Only people the viewer is allowed to see are listed.
            'direct_reports' => Employee::visibleTo($actor)
                ->where('manager_id', $this->id)
                ->orderBy('last_name')->get()
                ->map(fn (Employee $e) => [
                    'id' => $e->id, 'reference' => $e->reference(), 'full_name' => $e->full_name,
                    'employee_number' => $e->employee_number,
                ])->all(),
            'is_own_record' => $own,
            'abilities' => [
                'update' => $can('update'),
                'view_sensitive' => $can('viewSensitive'),
                'update_sensitive' => $can('updateSensitive'),
                'change_status' => $can('changeStatus'),
                'change_manager' => $can('changeManager'),
                'archive' => $can('archive'),
                'manage_account' => $can('manageAccount'),
                'view_history' => $can('viewHistory'),
                'view_documents' => $can('viewDocuments'),
                'manage_documents' => $can('manageDocuments'),
                'submit_documents' => $can('submitDocuments'),
                // Their own tab appears only once a case has been put to them.
                'view_cases' => $own
                    ? EmployeeCase::visibleTo($actor)->where('employee_id', $this->id)->exists()
                    : $actor->can(PermissionName::CasesView->value),
                'report_incident' => ! $own && $actor->can(PermissionName::CasesReport->value),
                'view_training' => $own || $actor->can(PermissionName::TrainingView->value),
            ],
        ];

        // Absent altogether, not merely empty, for anyone not entitled.
        if ($can('viewSensitive')) {
            $data['personal'] = [
                'date_of_birth' => $this->date_of_birth?->format('Y-m-d'),
                'gender' => $this->gender,
                'nationality' => $this->nationality,
                'personal_email' => $this->personal_email,
                'personal_phone' => $this->personal_phone,
                'residential_address' => $this->residential_address,
                'national_id_number' => $this->national_id_number,
                'kra_pin' => $this->kra_pin,
            ];
            $data['emergency_contacts'] = $this->emergencyContacts
                ->map->only(['name', 'relationship', 'phone', 'priority'])->values()->all();
            $data['next_of_kin'] = $this->nextOfKin
                ->map->only(['full_name', 'relationship', 'phone', 'email', 'address'])->values()->all();
        }

        // Present only in the response to the request that issued it.
        if ($this->resource->issuedCredentials) {
            $data['credentials'] = $this->resource->issuedCredentials;
        }

        return $data;
    }
}
