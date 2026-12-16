<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EmploymentStatus;
use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Department;
use App\Models\User;
use App\Notifications\AppNotification;
use App\Services\AuditLogger;
use App\Services\Notifier;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AnnouncementController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** Current announcements for the caller, or all of them for publishers. */
    public function index(Request $request): JsonResponse
    {
        $manage = $request->boolean('manage');

        if ($manage) {
            $this->permit(PermissionName::AnnouncementsManage);
        }

        $page = Announcement::query()->with('department')
            ->when(! $manage, fn ($q) => $q->currentFor($request->user()))
            ->orderByRaw('published_at IS NULL DESC')->orderByDesc('published_at')->orderByDesc('id')
            ->paginate(20);

        return ApiResponse::page($page, fn (Announcement $a) => $this->present($a));
    }

    public function save(Request $request, ?Announcement $announcement = null): JsonResponse
    {
        $this->permit(PermissionName::AnnouncementsManage);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:10000'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $creating = $announcement === null;
        $announcement ??= new Announcement;
        $announcement->fill($data);

        if ($creating) {
            $announcement->created_by = $request->user()->id;
        }

        $announcement->save();
        $this->audit->record('announcement.saved', $announcement);

        return ApiResponse::success($this->present($announcement->load('department')),
            $creating ? 'Draft saved.' : 'Announcement updated.', $creating ? 201 : 200);
    }

    public function publish(Announcement $announcement, Notifier $notifier): JsonResponse
    {
        $this->permit(PermissionName::AnnouncementsManage);

        DB::transaction(function () use ($announcement, $notifier) {
            $record = Announcement::lockForUpdate()->findOrFail($announcement->id);

            if ($record->published_at !== null) {
                throw ValidationException::withMessages(['announcement' => ['This announcement is already published.']]);
            }

            $today = now(config('app.org_timezone'))->toDateString();

            if ($record->expires_on && $record->expires_on->format('Y-m-d') < $today) {
                throw ValidationException::withMessages(['announcement' => ['The end date has passed.']]);
            }

            $record->forceFill(['published_at' => now()])->save();
            $this->audit->record('announcement.published', $record);

            $audience = User::where('is_active', true)->when($record->department_id, fn ($q, $id) => $q
                ->whereHas('employee', fn ($e) => $e
                    ->whereIn('department_id', Department::withDescendants([$id]))
                    ->whereIn('employment_status', EmploymentStatus::currentValues())))
                ->get();

            $notifier->send($audience,
                new AppNotification('announcements', 'New announcement', $record->title, '/announcements'));
        });

        return ApiResponse::success($this->present($announcement->refresh()->load('department')), 'Announcement published.');
    }

    /** Drafts are deleted; published announcements are withdrawn but kept. */
    public function destroy(Announcement $announcement): JsonResponse
    {
        $this->permit(PermissionName::AnnouncementsManage);

        if ($announcement->published_at === null) {
            $this->audit->record('announcement.deleted', $announcement);
            $announcement->delete();

            return ApiResponse::success(message: 'Draft deleted.');
        }

        $announcement->forceFill([
            'expires_on' => now(config('app.org_timezone'))->subDay()->toDateString(),
        ])->save();
        $this->audit->record('announcement.withdrawn', $announcement);

        return ApiResponse::success(message: 'Announcement withdrawn.');
    }

    private function present(Announcement $a): array
    {
        $expires = $a->expires_on?->format('Y-m-d');

        return [
            'id' => $a->id, 'title' => $a->title, 'body' => $a->body,
            'department_id' => $a->department_id, 'department' => $a->department?->name,
            'expires_on' => $expires,
            'published_at' => $a->published_at?->toIso8601String(),
            'state' => $a->published_at === null ? 'draft'
                : ($expires !== null && $expires < now(config('app.org_timezone'))->toDateString() ? 'expired' : 'published'),
        ];
    }
}
