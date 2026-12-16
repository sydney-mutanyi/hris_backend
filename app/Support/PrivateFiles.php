<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\File;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** One set of rules for every private upload and download. */
class PrivateFiles
{
    /** The content type is detected from the file, and the extension must agree. */
    public static function rules(bool $required = true): array
    {
        $extensions = config('hris.documents.extensions');

        return [
            $required ? 'required' : 'nullable',
            File::types($extensions)->max(config('hris.documents.max_kilobytes')),
            'extensions:'.implode(',', $extensions),
        ];
    }

    /** @return array{path: string, name: string} */
    public static function store(UploadedFile $file, string $directory): array
    {
        // A random name: nothing supplied by the uploader reaches the file system.
        $name = Str::uuid().'.'.Str::lower($file->getClientOriginalExtension());
        $path = $file->storeAs($directory, $name, config('hris.documents.disk'));

        if ($path === false) {
            throw new RuntimeException('The file could not be stored.');
        }

        return ['path' => $path, 'name' => Str::limit(basename($file->getClientOriginalName()), 200, '')];
    }

    /** Always an attachment, so uploaded content never renders in the application. */
    public static function download(?string $path, ?string $name): StreamedResponse
    {
        $disk = Storage::disk(config('hris.documents.disk'));
        abort_unless($path && $disk->exists($path), 404);

        return $disk->download($path, $name, ['Content-Type' => 'application/octet-stream']);
    }

    public static function delete(string $path): void
    {
        Storage::disk(config('hris.documents.disk'))->delete($path);
    }
}
