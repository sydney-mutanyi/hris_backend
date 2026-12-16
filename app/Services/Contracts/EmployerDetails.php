<?php

namespace App\Services\Contracts;

use App\Models\SystemSetting;

/** The employer as named in contracts, and who signs for it. */
class EmployerDetails
{
    private const KEY = 'employer';

    public const FIELDS = [
        'legal_name', 'postal_address', 'physical_address', 'registration_number',
        'signatory_name', 'signatory_title',
    ];

    /** @return array<string, ?string> */
    public function current(): array
    {
        return array_merge(array_fill_keys(self::FIELDS, null), SystemSetting::read(self::KEY, []));
    }

    /** @return array{old: array, new: array} */
    public function save(array $values): array
    {
        $old = $this->current();
        $new = array_merge($old, array_intersect_key($values, array_flip(self::FIELDS)));
        SystemSetting::write(self::KEY, $new);

        return ['old' => $old, 'new' => $new];
    }
}
