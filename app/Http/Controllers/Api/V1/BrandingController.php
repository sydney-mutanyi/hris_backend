<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Rules\ReadableWithWhiteText;
use App\Services\AuditLogger;
use App\Services\Branding;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BrandingController extends Controller
{
    /** Images only. SVG is left out because it can carry script. */
    private const LOGO_TYPES = ['png', 'jpg', 'jpeg', 'webp'];

    private const HEX = 'regex:/^#[0-9A-Fa-f]{6}$/';

    public function __construct(
        private readonly Branding $branding,
        private readonly AuditLogger $audit,
    ) {}

    /** Public: the sign-in page needs it. */
    public function show(): JsonResponse
    {
        return ApiResponse::success($this->branding->present());
    }

    /** Public, and only ever the logo chosen in the settings. */
    public function logo(): StreamedResponse
    {
        $disk = Storage::disk(config('hris.documents.disk'));
        $path = $this->branding->current()['logo_path'];
        abort_unless($path && $disk->exists($path), 404);

        return $disk->response($path, 'logo.'.pathinfo($path, PATHINFO_EXTENSION), [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->permit(PermissionName::SettingsManage);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'tagline' => ['nullable', 'string', 'max:120'],
            'primary_color' => ['required', 'bail', self::HEX, new ReadableWithWhiteText],
            'accent_color' => ['required', self::HEX],
            'interface_style' => ['sometimes', 'required', Rule::in(['standard', 'compact'])],
            'logo' => ['nullable', File::types(self::LOGO_TYPES)->max(2048),
                'extensions:'.implode(',', self::LOGO_TYPES), 'dimensions:max_width=4000,max_height=4000'],
            'remove_logo' => ['nullable', 'boolean'],
        ]);

        $change = $this->branding->save($data, $request->file('logo'), $request->boolean('remove_logo'));
        $this->audit->record('branding.saved', old: $change['old'], new: $change['new']);

        return ApiResponse::success($this->branding->present(), 'Branding saved.');
    }
}
