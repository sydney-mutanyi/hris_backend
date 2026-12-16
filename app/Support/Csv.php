<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class Csv
{
    /** @param array<string, string> $columns key => heading */
    public static function download(string $name, array $columns, Builder $query, callable $row): StreamedResponse
    {
        return response()->streamDownload(function () use ($columns, $query, $row) {
            // A large export may outlast the ordinary request limit and would be cut short.
            set_time_limit(300);
            $out = fopen('php://output', 'w');
            // Lets spreadsheet programs read accented names correctly.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_values($columns), escape: '');

            // Chunked by key so large exports do not exhaust memory.
            foreach ($query->lazyById(500) as $record) {
                $values = $row($record);
                fputcsv($out, array_map(fn (string $key) => self::safe($values[$key] ?? null), array_keys($columns)), escape: '');
            }

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Text that a spreadsheet would run as a formula is stored as plain text. */
    public static function safe(mixed $value): string
    {
        $text = (string) ($value ?? '');

        if ($text !== '' && ! is_numeric($text) && str_contains("=+-@\t\r", $text[0])) {
            return "'".$text;
        }

        return $text;
    }
}
