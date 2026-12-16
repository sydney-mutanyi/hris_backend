<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\Interview;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InterviewController extends Controller
{
    /** The caller's own panel assignments. */
    public function mine(Request $request): JsonResponse
    {
        $page = Interview::query()
            ->whereHas('panelists', fn ($q) => $q->whereKey($request->user()->id))
            ->with('application.candidate', 'application.vacancy', 'feedback')
            ->orderByDesc('scheduled_at')->paginate(20);

        return ApiResponse::page($page, fn (Interview $i) => [
            'id' => $i->id, 'reference' => $i->reference(), 'status' => $i->status, 'location' => $i->location,
            'scheduled_at' => $i->scheduled_at->toIso8601String(),
            'candidate' => $i->application->candidate->full_name,
            'vacancy' => $i->application->vacancy->title,
            'feedback_given' => $i->feedback->contains('user_id', $request->user()->id),
        ]);
    }

    public function show(Request $request, Interview $interview): JsonResponse
    {
        return $this->respond($request, $interview);
    }

    public function status(Request $request, Interview $interview, AuditLogger $audit): JsonResponse
    {
        $this->permit(PermissionName::RecruitmentManage);
        $data = $request->validate(['status' => ['required', Rule::in(['completed', 'cancelled'])]]);

        if ($interview->status !== 'scheduled') {
            throw ValidationException::withMessages(['status' => ['This interview is already closed.']]);
        }

        $interview->forceFill(['status' => $data['status']])->save();
        $audit->record('interview.'.$data['status'], $interview);

        return $this->respond($request, $interview, 'Interview updated.');
    }

    public function feedback(Request $request, Interview $interview, AuditLogger $audit): JsonResponse
    {
        // Only a panel member speaks, and only for themselves.
        abort_unless($interview->panelists()->whereKey($request->user()->id)->exists(), 403);

        if ($interview->status === 'cancelled') {
            throw ValidationException::withMessages(['rating' => ['This interview was cancelled.']]);
        }

        $data = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'recommendation' => ['required', Rule::in(['hire', 'hold', 'reject'])],
            'comments' => ['nullable', 'string', 'max:5000'],
        ]);

        $entry = $interview->feedback()->updateOrCreate(['user_id' => $request->user()->id], $data);
        $audit->record('interview.feedback_saved', $entry);

        return $this->respond($request, $interview, 'Feedback saved.');
    }

    private function respond(Request $request, Interview $interview, string $message = 'OK'): JsonResponse
    {
        $user = $request->user();
        $panel = $interview->panelists()->whereKey($user->id)->exists();
        $staff = $user->can(PermissionName::RecruitmentView->value);
        // Others are told nothing, not even that it exists.
        abort_unless($panel || $staff, 404);
        abort_if(! $staff && $interview->status === 'cancelled', 404);

        $i = Interview::with('application.candidate.documents', 'application.vacancy', 'panelists', 'feedback')
            ->findOrFail($interview->id);
        $own = $i->feedback->firstWhere('user_id', $user->id);

        return ApiResponse::success([
            'id' => $i->id, 'reference' => $i->reference(), 'status' => $i->status, 'location' => $i->location,
            'scheduled_at' => $i->scheduled_at->toIso8601String(), 'duration_minutes' => $i->duration_minutes,
            'application_id' => $staff ? $i->job_application_id : null,
            'application_reference' => $staff ? $i->application->reference() : null,
            'candidate' => [
                'id' => $i->application->candidate->id,
                'name' => $i->application->candidate->full_name,
                'documents' => $i->application->candidate->documents
                    ->map->only(['id', 'title', 'original_name'])->values(),
            ],
            'vacancy' => $i->application->vacancy->only(['title', 'description', 'requirements']),
            'panelists' => $i->panelists->pluck('name')->values(),
            'my_feedback' => $own?->only(['rating', 'recommendation', 'comments']),
            'abilities' => [
                'give_feedback' => $panel && $i->status !== 'cancelled',
                'manage' => $user->can(PermissionName::RecruitmentManage->value) && $i->status === 'scheduled',
            ],
        ], $message);
    }
}
