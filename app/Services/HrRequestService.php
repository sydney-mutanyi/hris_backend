<?php

namespace App\Services;

use App\Enums\PermissionName;
use App\Models\Employee;
use App\Models\HrRequest;
use App\Models\User;
use App\Notifications\AppNotification;
use App\Support\PrivateFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class HrRequestService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
    ) {}

    public function submit(Employee $employee, array $data, ?UploadedFile $file): HrRequest
    {
        $stored = $file ? PrivateFiles::store($file, "hr-requests/{$employee->id}") : null;

        try {
            return DB::transaction(function () use ($employee, $data, $stored) {
                $request = new HrRequest($data);
                $request->forceFill([
                    'employee_id' => $employee->id,
                    'attachment_path' => $stored['path'] ?? null,
                    'attachment_name' => $stored['name'] ?? null,
                ])->save();
                $this->audit->record('request.submitted', $request);
                $this->tellHandlers($request, 'New HR request', 'A new HR request is waiting.');

                return $request;
            });
        } catch (Throwable $e) {
            if ($stored) {
                PrivateFiles::delete($stored['path']);
            }

            throw $e;
        }
    }

    public function setStatus(User $actor, HrRequest $request, string $status): HrRequest
    {
        return DB::transaction(function () use ($actor, $request, $status) {
            $request = HrRequest::lockForUpdate()->findOrFail($request->id);

            if (! in_array($status, HrRequest::TRANSITIONS[$request->status], true)) {
                $this->fail('status', 'The request cannot move to that status.');
            }

            $old = $request->status;
            $request->forceFill([
                'status' => $status,
                'handled_by' => $actor->id,
                'closed_at' => in_array($status, ['resolved', 'rejected'], true) ? now() : null,
            ])->save();
            $this->audit->record('request.status_changed', $request, ['status' => $old], ['status' => $status]);
            $this->tellRequester($request, 'Your HR request status changed.');

            return $request;
        });
    }

    public function cancel(HrRequest $request): HrRequest
    {
        return DB::transaction(function () use ($request) {
            $request = HrRequest::lockForUpdate()->findOrFail($request->id);

            if (! $request->isOpen()) {
                $this->fail('status', 'This request is already closed.');
            }

            $request->forceFill(['status' => 'cancelled', 'closed_at' => now()])->save();
            $this->audit->record('request.cancelled', $request);

            return $request;
        });
    }

    public function comment(User $author, HrRequest $request, string $body, bool $internal, bool $asHandler): void
    {
        DB::transaction(function () use ($author, $request, $body, $internal, $asHandler) {
            if ($request->status === 'cancelled') {
                $this->fail('body', 'This request was cancelled.');
            }

            $request->comments()->create(['user_id' => $author->id, 'body' => $body, 'is_internal' => $internal]);
            $this->audit->record('request.commented', $request);

            if (! $asHandler) {
                $this->tellHandlers($request, 'HR request reply', 'An employee replied to an HR request.');
            } elseif (! $internal) {
                $this->tellRequester($request, 'HR replied to your request.');
            }
        });
    }

    public function respond(User $actor, HrRequest $request, UploadedFile $file): void
    {
        $stored = PrivateFiles::store($file, "hr-requests/{$request->employee_id}");
        $previous = $request->response_path;

        DB::transaction(function () use ($actor, $request, $stored) {
            $request->forceFill([
                'response_path' => $stored['path'], 'response_name' => $stored['name'], 'handled_by' => $actor->id,
            ])->save();
            $this->audit->record('request.document_attached', $request);
            $this->tellRequester($request, 'HR attached a document to your request.');
        });

        if ($previous) {
            PrivateFiles::delete($previous);
        }
    }

    private function tellRequester(HrRequest $request, string $body): void
    {
        $this->notifier->send([$request->employee->user],
            new AppNotification('requests', 'HR request updated', $body, "/requests/{$request->reference()}"));
    }

    private function tellHandlers(HrRequest $request, string $title, string $body): void
    {
        // Nobody is asked to handle their own request.
        $handlers = User::permission(PermissionName::RequestsProcess->value)->get()
            ->reject(fn (User $u) => $u->id === $request->employee->user_id);

        $this->notifier->send($handlers, new AppNotification('requests', $title, $body, "/requests/{$request->reference()}"));
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
