<?php

namespace App\Enums;

enum EmploymentType: string
{
    case Permanent = 'permanent';
    case Contract = 'contract';
    case PartTime = 'part_time';
    case Casual = 'casual';
    case Intern = 'intern';

    public function label(): string
    {
        return match ($this) {
            self::PartTime => 'Part time',
            default => $this->name,
        };
    }
}
