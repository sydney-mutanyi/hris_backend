<?php

namespace App\Services;

use App\Enums\PermissionName;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\User;
use App\Notifications\AppNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class DocumentService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
    ) {}

    public function store(User $actor, Employee $employee, UploadedFile $file, array $data, bool $submitted = false): EmployeeDocument
    {
        $disk = config('hris.documents.disk');
        // A random name: nothing supplied by the uploader reaches the file system.
        $name = Str::uuid().'.'.Str::lower($file->getClientOriginalExtension());
        $path = $file->storeAs("employee-documents/{$employee->id}", $name, $disk);

        if ($path === false) {
            throw new RuntimeException('The document could not be stored.');
        }

        try {
            return DB::transaction(function () use ($actor, $employee, $file, $data, $disk, $path, $submitted) {
                if ($replacesId = $data['replaces_id'] ?? null) {
                    $previous = $employee->documents()->lockForUpdate()->find($replacesId);

                    if (! $previous || EmployeeDocument::withTrashed()->where('replaces_id', $replacesId)->exists()) {
                        throw ValidationException::withMessages([
                            'replaces_id' => ['Only the latest version of a document can be replaced.'],
                        ]);
                    }
                }

                $document = $employee->documents()->create([
                    ...$data,
                    'disk' => $disk,
                    'path' => $path,
                    'original_name' => Str::limit(basename($file->getClientOriginalName()), 200, ''),
                    'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
                    'size' => $file->getSize(),
                    'checksum' => hash_file('sha256', $file->getRealPath()),
                    'uploaded_by' => $actor->id,
                    'status' => $submitted ? 'pending' : 'verified',
                ]);

                $this->audit->record($submitted ? 'document.submitted' : 'document.uploaded', $document, new: [
                    'employee_id' => $employee->id, 'title' => $document->title,
                ]);

                if ($submitted) {
                    $this->notifier->send($this->checkers($employee), new AppNotification(
                        'onboarding', 'Document to check',
                        "{$employee->full_name} handed in \"{$document->title}\".",
                        '/employees/'.$employee->reference().'?tab=documents',
                    ));
                }

                return $document;
            });
        } catch (Throwable $e) {
            Storage::disk($disk)->delete($path);

            throw $e;
        }
    }

    public function review(User $actor, EmployeeDocument $document, string $decision, ?string $note): EmployeeDocument
    {
        return DB::transaction(function () use ($actor, $document, $decision, $note) {
            $document = EmployeeDocument::lockForUpdate()->findOrFail($document->id);

            if ($document->status !== 'pending') {
                throw ValidationException::withMessages(['decision' => ['This document has already been checked.']]);
            }

            $document->forceFill([
                'status' => $decision, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note,
            ])->save();
            $this->audit->record('document.'.$decision, $document, new: ['employee_id' => $document->employee_id]);

            $employee = $document->employee;
            $this->notifier->send([$employee->user], new AppNotification(
                'onboarding',
                $decision === 'verified' ? 'Document accepted' : 'Document returned',
                $decision === 'verified'
                    ? "HR accepted \"{$document->title}\"."
                    : "HR returned \"{$document->title}\": {$note}",
                '/onboarding/mine',
            ));

            return $document;
        });
    }

    /** People who may check this employee's documents, never the employee themselves. */
    private function checkers(Employee $employee): iterable
    {
        return User::permission(PermissionName::DocumentsManage->value)->get()
            ->filter(fn (User $u) => $u->can('manageDocuments', $employee));
    }

    /** The file is kept so the record's history remains complete. */
    public function remove(EmployeeDocument $document): void
    {
        DB::transaction(function () use ($document) {
            $document->delete();
            $this->audit->record('document.removed', $document, old: [
                'employee_id' => $document->employee_id, 'title' => $document->title,
            ]);
        });
    }
}
