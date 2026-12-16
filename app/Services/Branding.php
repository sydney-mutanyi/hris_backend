<?php

namespace App\Services;

use App\Models\SystemSetting;
use App\Support\PrivateFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** The firm's name, tagline, colours and logo, as set by an administrator. */
class Branding
{
    private const KEY = 'branding';

    private const FIELDS = ['name', 'tagline', 'primary_color', 'accent_color', 'interface_style'];

    /** Stored choices over the configured defaults. A null logo means the bundled one. */
    public function current(): array
    {
        return array_merge(
            config('hris.branding'),
            ['logo_path' => null],
            SystemSetting::read(self::KEY, []),
        );
    }

    public function name(): string
    {
        return $this->current()['name'];
    }

    /** What the application may show to anyone, including on the sign-in page. */
    public function present(): array
    {
        $brand = $this->current();

        return [
            ...array_intersect_key($brand, array_flip(self::FIELDS)),
            // The version changes with the file, so browsers fetch a replacement.
            'logo_url' => $brand['logo_path']
                ? '/api/v1/branding/logo?v='.substr(md5($brand['logo_path']), 0, 8)
                : null,
        ];
    }

    /**
     * Sets aside a copy of the uploaded logo, so a document issued now still
     * prints with it after a change. Null when the application's own is in use.
     */
    public function keepLogoCopy(string $directory): ?string
    {
        $disk = Storage::disk(config('hris.documents.disk'));
        $path = $this->current()['logo_path'];

        if (! $path || ! $disk->exists($path)) {
            return null;
        }

        $bytes = $disk->get($path);
        // Named by content, so one logo is kept once.
        $copy = $directory.'/'.hash('sha256', $bytes).'.'.pathinfo($path, PATHINFO_EXTENSION);

        if (! $disk->exists($copy)) {
            $disk->put($copy, $bytes);
        }

        return $copy;
    }

    /** A kept image as an address that carries the picture itself. */
    public function inline(?string $path): ?string
    {
        $disk = Storage::disk(config('hris.documents.disk'));

        if (! $path || ! $disk->exists($path)) {
            return null;
        }

        return 'data:'.$disk->mimeType($path).';base64,'.base64_encode($disk->get($path));
    }

    public function save(array $values, ?UploadedFile $logo, bool $removeLogo): array
    {
        $old = $this->current();
        $new = array_merge($old, array_intersect_key($values, array_flip(self::FIELDS)));
        $new['tagline'] = $values['tagline'] ?? '';

        if ($logo) {
            $new['logo_path'] = PrivateFiles::store($logo, 'branding')['path'];
        } elseif ($removeLogo) {
            $new['logo_path'] = null;
        }

        SystemSetting::write(self::KEY, $new);

        if ($old['logo_path'] && $old['logo_path'] !== $new['logo_path']) {
            PrivateFiles::delete($old['logo_path']);
        }

        return ['old' => $old, 'new' => $new];
    }
}
