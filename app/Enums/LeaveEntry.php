<?php

namespace App\Enums;

/** Kinds of ledger entry. Each changes exactly one balance column. */
enum LeaveEntry: string
{
    case Entitlement = 'entitlement';
    case CarryOver = 'carry_over';
    case Adjustment = 'adjustment';
    case Reserve = 'reserve';
    case Release = 'release';
    case Deduct = 'deduct';
    case Restore = 'restore';

    public function column(): string
    {
        return match ($this) {
            self::Entitlement => 'entitled',
            self::CarryOver => 'carried_over',
            self::Adjustment => 'adjusted',
            self::Reserve, self::Release => 'pending',
            self::Deduct, self::Restore => 'used',
        };
    }
}
