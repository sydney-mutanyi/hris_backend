<?php

namespace App\Enums;

enum RoleName: string
{
    case SuperAdministrator = 'Super Administrator';
    case HrAdministrator = 'HR Administrator';
    case HrOfficer = 'HR Officer';
    case DepartmentHead = 'Department Head';
    case Supervisor = 'Supervisor';
    case Employee = 'Employee';
    case FinanceOfficer = 'Finance Officer';
}
