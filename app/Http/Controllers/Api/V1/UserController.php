<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\RoleName;
use App\Http\Controllers\Controller;
use App\Http\Requests\Users\AssignRolesRequest;
use App\Http\Requests\Users\IndexUsersRequest;
use App\Http\Requests\Users\StoreUserRequest;
use App\Http\Requests\Users\UpdateUserRequest;
use App\Http\Requests\Users\UpdateUserStatusRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\UserService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    /** Loaded up front so per-row ability checks do not query repeatedly. */
    private const RELATIONS = ['roles.permissions', 'permissions', 'employee'];

    public function __construct(private readonly UserService $users) {}

    public function index(IndexUsersRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $sort = $filters['sort'] ?? 'name';
        // Escape LIKE wildcards so they are searched for literally.
        $term = isset($filters['search']) ? '%'.addcslashes($filters['search'], '%_\\').'%' : null;

        $page = User::query()
            ->with(self::RELATIONS)
            ->when($term, fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', $term)->orWhere('email', 'like', $term)
                ->orWhereHas('employee', fn ($q) => $q->where('employee_number', 'like', $term))))
            ->when($filters['role'] ?? null, fn ($q, $role) => $q->role($role))
            ->when(isset($filters['is_active']), fn ($q) => $q->where('is_active', (bool) $filters['is_active']))
            ->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')
            ->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return ApiResponse::paginated(UserResource::collection($page));
    }

    public function show(User $user): JsonResponse
    {
        $this->authorize('view', $user);

        return $this->respond($user);
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $user = $this->users->create(
            $request->user(),
            $request->validated('name'),
            $request->validated('email'),
            $request->validated('roles') ?? [RoleName::Employee->value],
        );

        return $this->respond($user, 'Account created. The invitation email has been queued.', 201);
    }

    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        return $this->respond($this->users->update($user, $request->validated()), 'Account updated.');
    }

    public function updateStatus(UpdateUserStatusRequest $request, User $user): JsonResponse
    {
        $user = $this->users->setActive($user, $request->boolean('is_active'));

        return $this->respond($user, $user->is_active ? 'Account activated.' : 'Account deactivated.');
    }

    public function assignRoles(AssignRolesRequest $request, User $user): JsonResponse
    {
        $user = $this->users->syncRoles($request->user(), $user, $request->validated('roles'));

        return $this->respond($user, 'Roles updated.');
    }

    public function invite(User $user): JsonResponse
    {
        $this->authorize('invite', $user);
        $this->users->invite($user);

        return ApiResponse::success(message: 'The invitation email has been queued.');
    }

    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $this->authorize('resetPassword', $user);
        $data = $request->validate(['method' => ['required', Rule::in(['link', 'temporary'])]]);

        if ($data['method'] === 'link') {
            $this->users->sendPasswordLink($user);

            return ApiResponse::success(message: 'The password email has been queued.');
        }

        return ApiResponse::success(
            ['credentials' => $this->users->issueTemporaryPassword($user)],
            'Temporary password issued.',
        );
    }

    private function respond(User $user, string $message = 'OK', int $status = 200): JsonResponse
    {
        return ApiResponse::success(UserResource::make($user->load(self::RELATIONS)), $message, $status);
    }
}
