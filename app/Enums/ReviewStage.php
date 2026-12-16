<?php

namespace App\Enums;

/** Where a review stands, in the order it travels. */
enum ReviewStage: string
{
    case Planning = 'planning';
    case Self = 'self';
    case Supervisor = 'supervisor';
    case Head = 'head';
    case Hr = 'hr';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Planning => 'Setting objectives',
            self::Self => 'Self-assessment',
            self::Supervisor => 'Supervisor assessment',
            self::Head => 'Department head review',
            self::Hr => 'HR finalisation',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
        };
    }

    public function isOpen(): bool
    {
        return $this !== self::Completed && $this !== self::Cancelled;
    }

    /** @return list<string> */
    public static function openValues(): array
    {
        return array_values(array_map(
            fn (self $s) => $s->value,
            array_filter(self::cases(), fn (self $s) => $s->isOpen()),
        ));
    }
}
