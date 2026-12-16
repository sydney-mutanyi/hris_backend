<?php

namespace App\Enums;

/** Each module adds its permissions here when it is built. */
enum PermissionName: string
{
    case UsersView = 'users.view';
    case UsersCreate = 'users.create';
    case UsersUpdate = 'users.update';
    case UsersAssignRoles = 'users.assign-roles';
    case RolesView = 'roles.view';
    case RolesManage = 'roles.manage';

    case DepartmentsView = 'departments.view';
    case DepartmentsManage = 'departments.manage';
    case DesignationsManage = 'designations.manage';
    case EmployeesViewAll = 'employees.view-all';
    case EmployeesViewDepartment = 'employees.view-department';
    case EmployeesViewTeam = 'employees.view-team';
    case EmployeesManage = 'employees.manage';
    case EmployeesCreateAccount = 'employees.create-account';
    case EmployeesViewSensitive = 'employees.view-sensitive';
    case DocumentsView = 'documents.view';
    case DocumentsManage = 'documents.manage';

    case LeaveManage = 'leave.manage';
    case LeaveViewAll = 'leave.view-all';
    case LeaveApproveAssigned = 'leave.approve-assigned';
    case LeaveApproveHr = 'leave.approve-hr';
    case LeaveOverride = 'leave.override';
    case LeaveAdjustBalances = 'leave.adjust-balances';
    case LeaveViewAttachments = 'leave.view-attachments';
    case LeaveApplyOnBehalf = 'leave.apply-on-behalf';
    case LeaveAmend = 'leave.amend';

    case RecruitmentView = 'recruitment.view';
    case RecruitmentManage = 'recruitment.manage';
    case OnboardingView = 'onboarding.view';
    case OnboardingManage = 'onboarding.manage';
    case OffboardingView = 'offboarding.view';
    case OffboardingManage = 'offboarding.manage';

    case RequestsProcess = 'requests.process';
    case AnnouncementsManage = 'announcements.manage';
    case SettingsManage = 'settings.manage';

    case AuditView = 'audit.view';
    case ReportsExport = 'reports.export';

    case ContractsView = 'contracts.view';
    case ContractsManage = 'contracts.manage';
    case ContractsRecommend = 'contracts.recommend';
    case ContractTemplatesManage = 'contract-templates.manage';
    case ContractTemplatesApprove = 'contract-templates.approve';
    case ContractsOverride = 'contracts.override';
    case ContractsApproveAlone = 'contracts.approve-alone';

    case PerformanceViewAll = 'performance.view-all';
    case PerformanceManage = 'performance.manage';
    case PerformanceAssess = 'performance.assess';

    case TrainingView = 'training.view';
    case TrainingManage = 'training.manage';

    case CasesView = 'cases.view';
    case CasesManage = 'cases.manage';
    case CasesReport = 'cases.report';

    case AssetsView = 'assets.view';
    case AssetsManage = 'assets.manage';

    public function label(): string
    {
        return match ($this) {
            self::UsersView => 'View user accounts',
            self::UsersCreate => 'Create user accounts',
            self::UsersUpdate => 'Edit, activate and deactivate user accounts',
            self::UsersAssignRoles => 'Assign roles to users',
            self::RolesView => 'View roles and permissions',
            self::RolesManage => 'Change role permissions',
            self::DepartmentsView => 'View departments and designations',
            self::DepartmentsManage => 'Create and change departments',
            self::DesignationsManage => 'Create and change designations',
            self::EmployeesViewAll => 'View all employee records',
            self::EmployeesViewDepartment => 'View employees in departments they head',
            self::EmployeesViewTeam => 'View employees who report to them',
            self::EmployeesManage => 'Create, change and archive employee records',
            self::EmployeesCreateAccount => 'Manage employee sign-in accounts and password resets',
            self::EmployeesViewSensitive => 'View and edit personal details and contacts',
            self::DocumentsView => 'View employee documents',
            self::DocumentsManage => 'Upload and remove employee documents',
            self::LeaveManage => 'Manage leave types, policies, holidays and the working week',
            self::LeaveViewAll => 'View all leave applications, balances and reports',
            self::LeaveApproveAssigned => 'Approve leave for people they supervise or head',
            self::LeaveApproveHr => 'Give HR approval on leave',
            self::LeaveOverride => 'Decide or cancel any leave application',
            self::LeaveAdjustBalances => 'Adjust leave balances',
            self::LeaveViewAttachments => 'Open leave supporting documents',
            self::LeaveApplyOnBehalf => 'Apply for leave on behalf of other employees',
            self::LeaveAmend => "Change the dates of other people's pending or approved leave",
            self::RecruitmentView => 'View vacancies and applicants',
            self::RecruitmentManage => 'Manage recruitment',
            self::OnboardingView => 'View onboarding progress',
            self::OnboardingManage => 'Manage onboarding checklists and tasks',
            self::OffboardingView => 'View exits, handovers and clearance',
            self::OffboardingManage => 'Start and complete exits, and record exit interviews',
            self::RequestsProcess => 'Process HR requests',
            self::AnnouncementsManage => 'Publish announcements',
            self::SettingsManage => 'Change system settings and see email failures',
            self::AuditView => 'Read the audit log',
            self::ReportsExport => 'Export reports',
            self::ContractsView => 'View all employment contracts',
            self::ContractsManage => 'Prepare, decide and end contracts',
            self::ContractsRecommend => 'Recommend renewal for departments they head',
            self::ContractTemplatesManage => 'Write contract templates and send them for approval',
            self::ContractTemplatesApprove => 'Approve contract templates, salaries and additional terms',
            self::ContractsOverride => 'Act alone on contracts: approve and issue their own work, their own contract included',
            self::ContractsApproveAlone => 'Approve contract templates and contracts they prepared themselves, without a second person (never their own contract)',
            self::PerformanceViewAll => 'View all performance reviews',
            self::PerformanceManage => 'Manage review cycles and the rating scale, and finalise reviews',
            self::PerformanceAssess => 'Assess people they supervise or head',
            self::TrainingView => 'View all training records and certificates',
            self::TrainingManage => 'Record, verify and remove training records',
            self::CasesView => 'View disciplinary and grievance cases',
            self::CasesManage => 'Open, run and decide disciplinary and grievance cases',
            self::CasesReport => 'Report an incident about someone they supervise or head',
            self::AssetsView => 'View the asset register and who holds each item',
            self::AssetsManage => 'Add, issue, take back, repair and retire company assets',
        };
    }

    /**
     * Roles that receive this permission when it is first introduced.
     * Super Administrator receives everything not marked restricted.
     *
     * @return list<RoleName>
     */
    public function defaultRoles(): array
    {
        $hr = [RoleName::HrAdministrator, RoleName::HrOfficer];

        return match ($this) {
            self::DepartmentsView => [...$hr, RoleName::DepartmentHead, RoleName::Supervisor],
            self::DepartmentsManage, self::DesignationsManage,
            self::EmployeesManage, self::EmployeesCreateAccount => [RoleName::HrAdministrator],
            self::EmployeesViewAll, self::EmployeesViewSensitive,
            self::DocumentsView, self::DocumentsManage => $hr,
            self::EmployeesViewDepartment => [RoleName::DepartmentHead],
            self::EmployeesViewTeam => [RoleName::Supervisor],
            self::LeaveManage, self::LeaveOverride => [RoleName::HrAdministrator],
            self::LeaveViewAll, self::LeaveApproveHr,
            self::LeaveAdjustBalances, self::LeaveViewAttachments,
            self::LeaveApplyOnBehalf, self::LeaveAmend => $hr,
            self::LeaveApproveAssigned => [...$hr, RoleName::DepartmentHead, RoleName::Supervisor],
            self::RecruitmentView, self::RecruitmentManage,
            self::OnboardingView, self::OnboardingManage => $hr,
            self::OffboardingView => $hr,
            self::OffboardingManage => [RoleName::HrAdministrator],
            self::RequestsProcess => $hr,
            self::AnnouncementsManage, self::SettingsManage => [RoleName::HrAdministrator],
            self::ReportsExport => [...$hr, RoleName::DepartmentHead],
            // Audit access starts with Super Administrator only.
            self::ContractsView => $hr,
            self::ContractsManage => [RoleName::HrAdministrator],
            self::ContractsRecommend => [RoleName::DepartmentHead],
            self::ContractTemplatesManage => $hr,
            self::ContractTemplatesApprove, self::ContractsApproveAlone => [RoleName::HrAdministrator],
            self::PerformanceViewAll => $hr,
            self::PerformanceManage => [RoleName::HrAdministrator],
            self::PerformanceAssess => [...$hr, RoleName::DepartmentHead, RoleName::Supervisor],
            self::TrainingView, self::TrainingManage => $hr,
            // The most sensitive records: HR Administrators only, unless granted.
            self::CasesView, self::CasesManage => [RoleName::HrAdministrator],
            self::CasesReport => [RoleName::DepartmentHead, RoleName::Supervisor],
            self::AssetsView, self::AssetsManage => $hr,
            default => [],
        };
    }

    /**
     * What system administration alone does not hold: private HR data, and the
     * duties that belong to line management or that let someone act alone on
     * their own record (assessing people, approving their own contract).
     */
    public function isRestrictedFromSuperAdministrator(): bool
    {
        return in_array($this, [
            self::LeaveViewAttachments, self::RecruitmentView, self::RecruitmentManage, self::RequestsProcess,
            self::PerformanceViewAll, self::PerformanceManage, self::PerformanceAssess,
            self::CasesView, self::CasesManage, self::ContractsOverride,
        ], true);
    }
}
