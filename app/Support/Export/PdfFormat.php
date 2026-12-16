<?php

namespace App\Support\Export;

use Illuminate\Support\Carbon;

/** How values read on paper. Spreadsheets keep the raw values instead. */
final class PdfFormat
{
    private const DATE = '/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2})?$/';

    public static function value(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        $text = (string) $value;
        $parts = explode(' to ', $text);

        if (count($parts) === 2 && preg_match(self::DATE, $parts[0]) && preg_match(self::DATE, $parts[1])) {
            return self::date($parts[0]).' to '.self::date($parts[1]);
        }

        return preg_match(self::DATE, $text) ? self::date($text) : $text;
    }

    /**
     * Columns holding only numbers are lined up on the right.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<string> column keys
     */
    public static function numericColumns(array $columns, array $rows): array
    {
        return array_values(array_filter(array_keys($columns), function (string $key) use ($rows) {
            $values = array_filter(
                array_column($rows, $key),
                fn ($v) => $v !== null && $v !== '' && $v !== 'No limit',
            );

            return $values !== [] && array_filter($values, fn ($v) => ! is_int($v) && ! is_float($v)) === [];
        }));
    }

    private static function date(string $text): string
    {
        return Carbon::parse($text)->format(strlen($text) > 10 ? 'j M Y, H:i' : 'j M Y');
    }
}
