<?php

namespace App\Services;

use App\Support\Export\Document;
use App\Support\Export\PdfRenderer;
use App\Support\Export\XlsxRenderer;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/** Turns a document into a PDF or Excel download. */
class ExportService
{
    public const FORMATS = ['pdf', 'xlsx'];

    /** A PDF is laid out in memory; longer lists belong in a spreadsheet. */
    public const PDF_ROW_LIMIT = 1000;

    private const XLSX_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function __construct(private readonly PdfRenderer $pdf, private readonly XlsxRenderer $xlsx) {}

    public function ensureFitsPdf(int $rows): void
    {
        if ($rows > self::PDF_ROW_LIMIT) {
            throw ValidationException::withMessages(['format' => [
                'This report has '.number_format($rows).' rows, too many for a PDF (limit '
                .number_format(self::PDF_ROW_LIMIT).'). Narrow the filters or download it as Excel.',
            ]]);
        }
    }

    public function download(Document $document, string $format, string $name): Response
    {
        // A large file may outlast the ordinary request limit.
        set_time_limit(300);
        $file = Str::slug($name).'-'.now(config('app.org_timezone'))->format('Y-m-d').'.'.$format;
        $headers = ['Cache-Control' => 'private, no-store'];

        if ($format === 'pdf') {
            $bytes = $this->pdf->render($document);

            return response()->streamDownload(fn () => print ($bytes), $file, $headers + ['Content-Type' => 'application/pdf']);
        }

        $directory = storage_path('framework/cache/exports');
        File::ensureDirectoryExists($directory);
        $path = $directory.'/'.Str::uuid().'.xlsx';

        try {
            $this->xlsx->render($document, $path);
        } catch (\Throwable $e) {
            File::delete($path);
            throw $e;
        }

        return response()->download($path, $file, $headers + ['Content-Type' => self::XLSX_TYPE])->deleteFileAfterSend();
    }
}
