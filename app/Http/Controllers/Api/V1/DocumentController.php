<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Http\Resources\DocumentResource;
use App\Models\DocumentCategory;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Services\AuditLogger;
use App\Services\DocumentService;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentController extends Controller
{
    private const RELATIONS = ['category', 'uploader', 'replacement', 'reviewer'];

    public function __construct(
        private readonly DocumentService $documents,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('viewDocuments', $employee);

        $documents = $this->readable($request, $employee)->with(self::RELATIONS)->latest('id')->get();

        return ApiResponse::success(DocumentResource::collection($documents));
    }

    public function store(Request $request, Employee $employee): JsonResponse
    {
        // HR files a document directly; an employee hands one in for HR to check.
        $submitting = ! $request->user()->can('manageDocuments', $employee);
        $this->authorize($submitting ? 'submitDocuments' : 'manageDocuments', $employee);

        $category = DocumentCategory::find($request->integer('document_category_id'));
        $categories = Rule::exists('document_categories', 'id')->where('is_active', true);
        $data = $request->validate([
            'document_category_id' => ['required', 'integer', $submitting ? $categories->where('visible_to_employee', true) : $categories],
            'title' => ['required', 'string', 'max:200'],
            'issued_on' => ['nullable', 'date_format:Y-m-d'],
            'expires_on' => [
                $category?->requires_expiry ? 'required' : 'nullable',
                'date_format:Y-m-d',
                ...($request->filled('issued_on') ? ['after_or_equal:issued_on'] : []),
            ],
            'replaces_id' => [$submitting ? 'prohibited' : 'nullable', 'integer'],
            'file' => [
                'required',
                // The content type is detected from the file, and the extension must agree.
                File::types(config('hris.documents.extensions'))->max(config('hris.documents.max_kilobytes')),
                'extensions:'.implode(',', config('hris.documents.extensions')),
            ],
        ]);

        unset($data['file']);
        $document = $this->documents->store($request->user(), $employee, $request->file('file'), $data, $submitting);

        return ApiResponse::success(
            DocumentResource::make($document->load(self::RELATIONS)),
            $submitting ? 'Document handed in. HR will check it.' : 'Document uploaded.',
            201,
        );
    }

    public function download(Request $request, Employee $employee, int $document): StreamedResponse
    {
        $this->authorize('viewDocuments', $employee);
        $record = $this->readable($request, $employee)->findOrFail($document);
        $disk = Storage::disk($record->disk);
        abort_unless($disk->exists($record->path), 404);

        // Viewing fetches the same file under the same permission; it is logged as a view.
        $this->audit->record($request->boolean('view') ? 'document.viewed' : 'document.downloaded', $record, new: ['employee_id' => $employee->id]);

        // Always an attachment, so uploaded content never renders in the application's origin.
        return $disk->download($record->path, $record->original_name, [
            'Content-Type' => 'application/octet-stream',
        ]);
    }

    public function destroy(Request $request, Employee $employee, int $document): JsonResponse
    {
        // An employee may take back what they handed in until HR has checked it.
        if ($request->user()->can('manageDocuments', $employee)) {
            $record = $employee->documents()->findOrFail($document);
        } else {
            $this->authorize('submitDocuments', $employee);
            $record = $employee->documents()->where('status', 'pending')
                ->where('uploaded_by', $request->user()->id)->findOrFail($document);
        }

        $this->documents->remove($record);

        return ApiResponse::success(message: 'Document removed.');
    }

    /** HR accepts or turns back a document an employee handed in. */
    public function review(Request $request, Employee $employee, int $document): JsonResponse
    {
        $this->authorize('manageDocuments', $employee);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['verified', 'rejected'])],
            'note' => [$request->input('decision') === 'rejected' ? 'required' : 'nullable', 'string', 'max:500'],
        ]);
        $record = $employee->documents()->where('status', 'pending')->findOrFail($document);
        $record = $this->documents->review($request->user(), $record, $data['decision'], $data['note'] ?? null);

        return ApiResponse::success(
            DocumentResource::make($record->load(self::RELATIONS)),
            $data['decision'] === 'verified' ? 'Document accepted.' : 'Document returned to the employee.',
        );
    }

    public function categories(): JsonResponse
    {
        return ApiResponse::success(DocumentCategory::orderBy('name')->get()->map(fn ($c) => $this->category($c)));
    }

    public function storeCategory(Request $request): JsonResponse
    {
        return $this->saveCategory($request, new DocumentCategory, 'Category created.', 201);
    }

    public function updateCategory(Request $request, DocumentCategory $category): JsonResponse
    {
        return $this->saveCategory($request, $category, 'Category updated.');
    }

    private function saveCategory(Request $request, DocumentCategory $category, string $message, int $status = 200): JsonResponse
    {
        abort_unless($request->user()->can(PermissionName::DocumentsManage->value), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100',
                Rule::unique('document_categories', 'name')->ignore($category->exists ? $category : null)],
            'visible_to_employee' => ['required', 'boolean'],
            'requires_expiry' => ['required', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $category->fill($data)->save();
        $this->audit->record('document_category.saved', $category, new: $data);

        return ApiResponse::success($this->category($category), $message, $status);
    }

    /** Employees reading their own file never see HR-only categories. */
    private function readable(Request $request, Employee $employee): Builder
    {
        $query = EmployeeDocument::query()->where('employee_id', $employee->id);

        if ($employee->isOwnedBy($request->user())) {
            $query->whereHas('category', fn ($q) => $q->where('visible_to_employee', true));
        }

        return $query;
    }

    private function category(DocumentCategory $c): array
    {
        return $c->only(['id', 'name', 'visible_to_employee', 'requires_expiry', 'is_active']);
    }
}
