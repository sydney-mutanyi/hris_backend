<?php

namespace App\Services\Contracts;

use App\Services\Branding;
use Carbon\CarbonInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;

/** A contract as an A4 PDF, laid out like the sheet on screen. */
class ContractPdf
{
    public function __construct(
        private readonly WordingHtml $html,
        private readonly EmployerDetails $employer,
        private readonly Branding $branding,
    ) {}

    /**
     * @param  array<string, ?string>  $signature  as kept with the wording
     * @param  ?string  $logo  a data URI; null for the application's own logo
     * @param  bool  $draft  marks a preview that has not been issued
     */
    public function render(string $content, array $signature, ?string $logo, string $reference, ?CarbonInterface $issuedAt, bool $draft): string
    {
        $brand = $this->branding->current();
        $cache = storage_path('framework/cache/dompdf');
        File::ensureDirectoryExists($cache);

        // Nothing in a contract may reach the network or run code.
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('Times-Roman');
        $options->setTempDir($cache);
        $options->setFontCache($cache);

        $data = [
            'title' => "Employment contract {$reference}",
            'body' => $this->html->render($content),
            'signature' => $signature,
            'logo' => $logo ?? $this->bundledLogo(),
            'letterhead' => $this->letterhead(),
            'reference' => $reference,
            'issuedOn' => $issuedAt?->timezone(config('app.org_timezone'))->format('j F Y') ?? '',
            'draft' => $draft,
            'primary' => $brand['primary_color'],
            'accent' => $brand['accent_color'],
        ];
        $html = view('exports.contract', $data + ['font' => "'Times New Roman', Times, serif"])->render();
        $family = 'Times-Roman';

        // The core serif covers Western European letters only.
        if (! $this->fitsCoreFont($html)) {
            $family = 'DejaVu Serif';
            $html = str_replace("font-family: 'Times New Roman', Times, serif;", "font-family: 'DejaVu Serif';", $html);
        }

        $pdf = new Dompdf($options);
        $pdf->setPaper('A4', 'portrait');
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->render();
        $this->footer($pdf, $signature['employer_name'] ?? '', $reference, $draft, $family);

        return $pdf->output();
    }

    /** The employer's addresses under its name, as on screen. @return list<string> */
    public function letterhead(): array
    {
        $employer = $this->employer->current();

        return array_values(array_filter([
            $employer['physical_address'] ?? null,
            $employer['postal_address'] ?? null,
            filled($employer['registration_number'] ?? null) ? 'Registration '.$employer['registration_number'] : null,
        ], 'filled'));
    }

    /** On every page: who and which contract, a box for the employee's initials, and the page number. */
    private function footer(Dompdf $pdf, string $employer, string $reference, bool $draft, string $family): void
    {
        $canvas = $pdf->getCanvas();
        $metrics = $pdf->getFontMetrics();
        $font = $metrics->getFont($family);
        $grey = [0.37, 0.4, 0.45];
        $y = $canvas->get_height() - 40;
        $left = 54;
        $right = $canvas->get_width() - 54;

        // Drawn on the page itself, so its faintness touches nothing else.
        if ($draft) {
            $bold = $metrics->getFont($family, 'bold');
            $canvas->page_script(function (int $page, int $pages, $canvas) use ($bold) {
                $canvas->set_opacity(0.09);
                $canvas->text(150, 560, 'DRAFT', $bold, 110, [0.71, 0.14, 0.09], 8, 0, -35);
                $canvas->set_opacity(1);
            });
        }

        $canvas->page_script(fn (int $page, int $pages, $canvas) => $canvas->line($left, $y - 8, $right, $y - 8, [0.84, 0.85, 0.87], 0.5));
        $text = trim("{$employer}  ·  Contract {$reference}".($draft ? '  ·  Draft' : '').'  ·  Confidential', ' ·');
        $canvas->page_text($left, $y, $text, $font, 7.5, $grey);
        $canvas->page_text($left, $y + 12, 'Employee initials: ________', $font, 7.5, $grey);
        $page = 'Page {PAGE_NUM} of {PAGE_COUNT}';
        $width = $metrics->getTextWidth('Page 00 of 00', $font, 7.5);
        $canvas->page_text($right - $width, $y, $page, $font, 7.5, $grey);
    }

    private function fitsCoreFont(string $text): bool
    {
        $converted = mb_convert_encoding($text, 'Windows-1252', 'UTF-8');

        return mb_convert_encoding($converted, 'UTF-8', 'Windows-1252') === $text;
    }

    private function bundledLogo(): ?string
    {
        $bundled = resource_path('brand/logo.jpg');

        return is_file($bundled) ? 'data:image/jpeg;base64,'.base64_encode(file_get_contents($bundled)) : null;
    }
}
