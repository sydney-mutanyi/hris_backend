<?php

namespace App\Support\Export;

use App\Services\Branding;
use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Rows are written as they are read, so large reports do not exhaust memory.
 * Text is always stored as text: nothing a person typed becomes a formula.
 */
class XlsxRenderer
{
    private const WIDE = ['name', 'subject', 'vacancy', 'department', 'designation', 'title', 'email', 'roles', 'details', 'reason', 'action', 'label', 'value', 'text'];

    public function __construct(private readonly Branding $branding) {}

    public function render(Document $document, string $path): void
    {
        $brand = $this->branding->current();
        $primary = strtoupper(ltrim($brand['primary_color'], '#'));
        $company = new Style(fontBold: true, fontSize: 14, fontColor: $primary);
        $title = new Style(fontBold: true, fontSize: 12);
        $muted = new Style(fontItalic: true, fontColor: '6B7280');
        $header = new Style(fontBold: true, fontColor: 'FFFFFF', backgroundColor: $primary);
        $label = new Style(fontBold: true);

        $writer = new Writer;
        $writer->openToFile($path);
        $used = [];

        foreach ($document->sections as $index => $section) {
            // Signature lines belong on paper only.
            if ($section->kind === 'signatures') {
                continue;
            }

            $sheet = $index === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName($this->sheetName($section->heading ?: $document->title, $used));

            $top = [
                [$brand['name'], $company],
                [$document->title, $title],
                ['Generated '.$document->generated(), $muted],
            ];
            if ($document->details) {
                $top[] = [implode('  |  ', array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($document->details), $document->details)), $muted];
            }

            $columns = $section->kind === 'table' ? array_keys($section->columns) : ['label', 'value'];
            foreach ($columns as $i => $key) {
                $sheet->setColumnWidth(in_array($key, self::WIDE, true) ? 28 : 16, $i + 1);
            }
            if ($section->kind === 'table') {
                // Titles, a blank line and the headings stay in view while scrolling.
                $sheet->setSheetView(new SheetView(freezeRow: count($top) + 3));
            }

            foreach ($top as [$text, $style]) {
                $writer->addRow(new Row([new Cell\StringCell($text, $style)]));
            }
            $writer->addRow(new Row([]));

            if ($section->kind === 'table') {
                $writer->addRow(new Row(array_map(fn (string $h) => new Cell\StringCell($h, $header), array_values($section->columns))));
                foreach ($section->rows as $record) {
                    $writer->addRow(new Row(array_map(fn (string $key) => $this->cell($record[$key] ?? null), $columns)));
                }
            } elseif ($section->kind === 'facts') {
                foreach ($section->facts as $name => $value) {
                    $writer->addRow(new Row([new Cell\StringCell($name, $label), $this->cell($value)]));
                }
            } else {
                $writer->addRow(new Row([new Cell\StringCell($section->text, new Style(shouldWrapText: true))]));
            }
        }

        $writer->close();
    }

    /** Numbers and dates are stored as such, so they can be added up and sorted. */
    private function cell(mixed $value): Cell
    {
        if (is_int($value) || is_float($value)) {
            return new Cell\NumericCell($value);
        }

        $text = (string) ($value ?? '');

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text)) {
            return new Cell\DateTimeCell(new DateTimeImmutable($text), new Style(format: 'yyyy-mm-dd'));
        }

        return new Cell\StringCell($text);
    }

    /** Sheet names are short, unique and free of the characters Excel refuses. */
    private function sheetName(string $wanted, array &$used): string
    {
        $base = trim(mb_substr(preg_replace('/[\\\\\/?*:\[\]\']+/', ' ', $wanted), 0, 28)) ?: 'Sheet';
        $name = $base;

        for ($n = 2; in_array(mb_strtolower($name), $used, true); $n++) {
            $name = "{$base} {$n}";
        }

        $used[] = mb_strtolower($name);

        return $name;
    }
}
