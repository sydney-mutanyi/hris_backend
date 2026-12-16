<?php

namespace App\Enums;

enum LeaveStatus: string
{
    case Draft = 'draft';
    case Pending = 'pending';
    case UnderReview = 'under_review';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    /** Awaiting a decision. */
    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::UnderReview;
    }

    /** @return list<string> */
    public static function openValues(): array
    {
        return [self::Pending->value, self::UnderReview->value];
    }

    /** Statuses that occupy the dates. @return list<string> */
    public static function blockingValues(): array
    {
        return [...self::openValues(), self::Approved->value];
    }

    public function label(): string
    {
        return $this === self::UnderReview ? 'Under review' : $this->name;
    }
}
