<?php

namespace App\Support\Export;

use App\Services\Branding;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;

class PdfRenderer
{
    public function __construct(private readonly Branding $branding) {}

    public function render(Document $document): string
    {
        // Page layout holds the whole document at once.
        if (ini_get('memory_limit') !== '-1' && ini_parse_quantity(ini_get('memory_limit')) < 768 * 1024 * 1024) {
            ini_set('memory_limit', '768M');
        }

        $brand = $this->branding->current();
        $cache = storage_path('framework/cache/dompdf');
        File::ensureDirectoryExists($cache);

        // Nothing in a document may reach the network or run code.
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('Helvetica');
        $options->setTempDir($cache);
        $options->setFontCache($cache);

        $data = ['document' => $document, 'brand' => $brand, 'logo' => $this->logo($brand['logo_path'])];
        $html = view('exports.document', $data + ['font' => 'Helvetica, sans-serif'])->render();
        $family = 'Helvetica';

        // Helvetica reads best but covers Western European letters only.
        if (! $this->fitsHelvetica($html)) {
            $family = 'DejaVu Sans';
            $html = str_replace('font-family: Helvetica, sans-serif;', "font-family: 'DejaVu Sans';", $html);
        }

        $pdf = new Dompdf($options);
        $pdf->setPaper('A4', $document->isWide() ? 'landscape' : 'portrait');
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->render();

        $this->footer($pdf, "{$brand['name']}  ·  {$document->title}  ·  Confidential", $family);

        return $pdf->output();
    }

    /** Printed on every page, with the page number against the right margin. */
    private function footer(Dompdf $pdf, string $text, string $family): void
    {
        $canvas = $pdf->getCanvas();
        $metrics = $pdf->getFontMetrics();
        $font = $metrics->getFont($family);
        $grey = [0.42, 0.45, 0.5];
        $y = $canvas->get_height() - 26;
        // Measured with figures as wide as any the page count will show.
        $width = $metrics->getTextWidth('Page 00 of 00', $font, 8);

        $canvas->page_text(36, $y, $text, $font, 8, $grey);
        $canvas->page_text($canvas->get_width() - 36 - $width, $y, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 8, $grey);
    }

    private function fitsHelvetica(string $text): bool
    {
        $converted = mb_convert_encoding($text, 'Windows-1252', 'UTF-8');

        return mb_convert_encoding($converted, 'UTF-8', 'Windows-1252') === $text;
    }

    /** The uploaded logo, otherwise the one that ships with the application. */
    private function logo(?string $path): ?string
    {
        $uploaded = $this->branding->inline($path);

        if ($uploaded) {
            return $uploaded;
        }

        $bundled = resource_path('brand/logo.jpg');

        return is_file($bundled) ? 'data:image/jpeg;base64,'.base64_encode(file_get_contents($bundled)) : null;
    }
}
