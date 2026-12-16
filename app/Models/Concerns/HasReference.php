<?php

namespace App\Models\Concerns;

/**
 * A readable name for a record, used in page addresses in place of its bare
 * number, such as LV-2026-0012. It is worked out from the record, so nothing
 * extra is stored. It is not a secret: access is checked as before.
 *
 * Each model names its own REFERENCE_PREFIX.
 */
trait HasReference
{
    public function reference(): string
    {
        return sprintf('%s-%s-%04d', static::REFERENCE_PREFIX, $this->created_at->format('Y'), $this->getKey());
    }

    /**
     * The id meant by a reference. A plain number is still understood, for
     * links sent before references existed. Anything else gives 0, which
     * matches no record.
     */
    public static function idFromReference(string $value): int
    {
        if (ctype_digit($value)) {
            return (int) $value;
        }

        if (! preg_match('/^'.static::REFERENCE_PREFIX.'-(\d{4})-(\d+)$/i', $value, $parts)) {
            return 0;
        }

        $record = static::query()->withoutGlobalScopes()->find((int) $parts[2]);

        return $record && $record->created_at->format('Y') === $parts[1] ? (int) $parts[2] : 0;
    }

    public static function referenceFor(?int $id): ?string
    {
        return $id ? static::query()->withoutGlobalScopes()->find($id)?->reference() : null;
    }
}
