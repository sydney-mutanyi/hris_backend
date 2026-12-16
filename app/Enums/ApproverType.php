<?php

namespace App\Enums;

enum ApproverType: string
{
    case Supervisor = 'supervisor';
    case DepartmentHead = 'department_head';
    case Hr = 'hr';

    public function label(): string
    {
        return match ($this) {
            self::Supervisor => 'Supervisor',
            self::DepartmentHead => 'Department head',
            self::Hr => 'HR',
        };
    }
}
