<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EmploymentStatus;
use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Employee;
use App\Models\Equipment;
use App\Services\AssetService;
use App\Services\ExpiryService;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The company asset register: what the firm owns and who holds it. */
class AssetController extends Controller
{
    public function __construct(private readonly AssetService $assets) {}

    public function lookups(): JsonResponse
    {
        $this->permit(PermissionName::AssetsView);

        return ApiResponse::success([
            'categories' => collect(Asset::CATEGORIES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
            'conditions' => Asset::CONDITIONS,
            'statuses' => Asset::STATUSES,
        ]);
    }

    /** Counts for the top of the register. */
    public function summary(ExpiryService $expiry): JsonResponse
    {
        $this->permit(PermissionName::AssetsView);
        $today = $expiry->today();
        $counts = Asset::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return ApiResponse::success([
            ...collect(Asset::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)])->all(),
            'value' => (float) Asset::query()->whereNotIn('status', ['retired', 'lost'])->sum('purchase_cost'),
            'warranty_expiring' => Asset::query()->whereNotIn('status', ['retired', 'lost'])
                ->whereBetween('warranty_expires_on', [$today->toDateString(), $today->addDays(60)->toDateString()])->count(),
        ]);
    }

    public function index(Request $request, ExpiryService $expiry): JsonResponse
    {
        $this->permit(PermissionName::AssetsView);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(Asset::STATUSES)],
            'category' => ['nullable', Rule::in(array_keys(Asset::CATEGORIES))],
            'employee_id' => ['nullable', 'integer'],
            'warranty_expiring' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $today = $expiry->today();

        $query = Asset::query()->with('holding.employee')
            ->when($filters['status'] ?? null, fn (Builder $q, $v) => $q->where('status', $v))
            ->when($filters['category'] ?? null, fn (Builder $q, $v) => $q->where('category', $v))
            ->when($filters['employee_id'] ?? null, fn (Builder $q, $v) => $q->whereHas('holding', fn (Builder $h) => $h->where('employee_id', $v)))
            ->when($request->boolean('warranty_expiring'), fn (Builder $q) => $q->whereNotIn('status', ['retired', 'lost'])
                ->whereBetween('warranty_expires_on', [$today->toDateString(), $today->addDays(60)->toDateString()]));

        foreach (preg_split('/\s+/', trim($filters['search'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $term = '%'.addcslashes($word, '%_\\').'%';
            $query->where(fn (Builder $q) => $q->where('tag', 'like', $term)->orWhere('name', 'like', $term)
                ->orWhere('serial_number', 'like', $term)->orWhere('make', 'like', $term)->orWhere('model', 'like', $term)
                ->orWhereHas('holding.employee', fn (Builder $e) => $e->where('first_name', 'like', $term)
                    ->orWhere('last_name', 'like', $term)->orWhere('employee_number', 'like', $term)));
        }

        return ApiResponse::page($query->orderByDesc('id')->paginate(20), fn (Asset $a) => $this->present($a));
    }

    public function show(Asset $asset): JsonResponse
    {
        $this->permit(PermissionName::AssetsView);

        return ApiResponse::success($this->present($asset->load('holding.employee', 'issues.employee'), history: true));
    }

    public function store(Request $request): JsonResponse
    {
        $this->permit(PermissionName::AssetsManage);
        $asset = $this->assets->create($request->user(), $this->validated($request));

        return ApiResponse::success($this->present($asset->refresh()), 'Asset added.', 201);
    }

    public function update(Request $request, Asset $asset): JsonResponse
    {
        $this->permit(PermissionName::AssetsManage);
        abort_if(in_array($asset->status, ['retired', 'lost'], true), 422, 'A written-off item cannot be edited.');
        $asset = $this->assets->update($request->user(), $asset, $this->validated($request, $asset));

        return ApiResponse::success($this->present($asset->load('holding.employee')), 'Asset saved.');
    }

    public function assign(Request $request, Asset $asset): JsonResponse
    {
        $this->permit(PermissionName::AssetsManage);
        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'assigned_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $employee = Employee::query()->visibleTo($request->user())
            ->whereIn('employment_status', EmploymentStatus::currentValues())->find($data['employee_id']);
        abort_if($employee === null, 422, 'Choose a current employee.');

        $asset = $this->assets->assign($request->user(), $asset, $employee, $data);

        return ApiResponse::success($this->present($asset->load('holding.employee')), 'Asset issued.');
    }

    public function receive(Request $request, Asset $asset): JsonResponse
    {
        $this->permit(PermissionName::AssetsManage);
        $data = $request->validate([
            'returned_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'condition' => ['required', Rule::in(Asset::CONDITIONS)],
            'outcome' => ['nullable', Rule::in(['available', 'in_repair'])],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        return ApiResponse::success($this->present($this->assets->receive($request->user(), $asset, $data)->load('holding.employee')),
            'Return recorded.');
    }

    public function status(Request $request, Asset $asset): JsonResponse
    {
        $this->permit(PermissionName::AssetsManage);
        $data = $request->validate([
            'status' => ['required', Rule::in(['available', 'in_repair', 'lost', 'retired'])],
            'reason' => ['nullable', 'string', 'max:500'],
            'on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);
        $asset = $this->assets->setStatus($request->user(), $asset, $data['status'], $data['reason'] ?? null,
            $data['on'] ?? now()->toDateString());

        return ApiResponse::success($this->present($asset->load('holding.employee')), 'Status changed.');
    }

    private function validated(Request $request, ?Asset $asset = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'category' => ['required', Rule::in(array_keys(Asset::CATEGORIES))],
            'make' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'serial_number' => ['nullable', 'string', 'max:100',
                Rule::unique('assets', 'serial_number')->ignore($asset?->id)],
            'purchased_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'purchase_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'supplier' => ['nullable', 'string', 'max:150'],
            'warranty_expires_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:purchased_on'],
            'location' => ['nullable', 'string', 'max:150'],
            'condition' => ['required', Rule::in(Asset::CONDITIONS)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
    }

    private function present(Asset $a, bool $history = false): array
    {
        $holder = $a->holding?->employee;

        return [
            ...$a->only(['id', 'tag', 'name', 'category', 'make', 'model', 'serial_number', 'supplier', 'location',
                'condition', 'status', 'notes', 'retire_reason']),
            'category_label' => Asset::CATEGORIES[$a->category] ?? $a->category,
            'purchase_cost' => $a->purchase_cost,
            'purchased_on' => $a->purchased_on?->format('Y-m-d'),
            'warranty_expires_on' => $a->warranty_expires_on?->format('Y-m-d'),
            'retired_on' => $a->retired_on?->format('Y-m-d'),
            'holder' => $holder ? [
                'id' => $holder->id, 'reference' => $holder->reference(), 'full_name' => $holder->full_name,
                'employee_number' => $holder->employee_number, 'assigned_on' => $a->holding->assigned_on->format('Y-m-d'),
            ] : null,
            ...($history ? ['history' => $a->issues->map(fn (Equipment $i) => [
                'id' => $i->id,
                'employee' => ['id' => $i->employee->id, 'reference' => $i->employee->reference(), 'full_name' => $i->employee->full_name],
                'assigned_on' => $i->assigned_on->format('Y-m-d'),
                'returned_on' => $i->returned_on?->format('Y-m-d'),
                'condition_out' => $i->condition_out, 'condition_in' => $i->condition_in, 'notes' => $i->notes,
            ])->values()] : []),
        ];
    }
}
