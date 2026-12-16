<?php

namespace App\Enums;

enum EmploymentStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Resigned = 'resigned';
    case Terminated = 'terminated';
    case Retired = 'retired';
    case ContractEnded = 'contract_ended';

    /** Whether the person is still employed. */
    public function isCurrent(): bool
    {
        return in_array($this, [self::Active, self::Suspended], true);
    }

    /** @return list<string> */
    public static function currentValues(): array
    {
        return array_values(array_map(
            fn (self $s) => $s->value,
            array_filter(self::cases(), fn (self $s) => $s->isCurrent()),
        ));
    }

    public function label(): string
    {
        return match ($this) {
            self::ContractEnded => 'Contract ended',
            default => $this->name,
        };
    }
}
