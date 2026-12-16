<?php

namespace Tests\Feature;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SuperAdministratorScopeTest extends TestCase
{
    public function test_system_administration_does_not_hold_private_hr_data_or_the_right_to_act_alone(): void
    {
        $held = Role::findByName(RoleName::SuperAdministrator->value, 'web')->permissions->pluck('name');

        foreach ([
            PermissionName::CasesView, PermissionName::CasesManage, PermissionName::RecruitmentView,
            PermissionName::RecruitmentManage, PermissionName::RequestsProcess, PermissionName::LeaveViewAttachments,
            PermissionName::PerformanceViewAll, PermissionName::PerformanceManage, PermissionName::PerformanceAssess,
            PermissionName::ContractsOverride,
        ] as $permission) {
            $this->assertFalse($held->contains($permission->value), "{$permission->value} should not be held");
        }
    }

    public function test_it_holds_everything_else_needed_to_run_the_system(): void
    {
        $held = Role::findByName(RoleName::SuperAdministrator->value, 'web')->permissions->pluck('name');

        foreach ([
            PermissionName::UsersView, PermissionName::UsersAssignRoles, PermissionName::RolesManage,
            PermissionName::AuditView, PermissionName::SettingsManage, PermissionName::EmployeesManage,
            PermissionName::EmployeesCreateAccount, PermissionName::LeaveOverride, PermissionName::ContractsManage,
        ] as $permission) {
            $this->assertTrue($held->contains($permission->value), "{$permission->value} should be held");
        }
    }
}
