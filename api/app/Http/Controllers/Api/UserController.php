<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\SessionResource;
use App\Http\Resources\UserResource;
use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use App\Support\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    /** Staff, paginated. `status` = active (default) · inactive · all. */
    public function index(Request $request)
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', 'string'],
            'branch_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'all'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $status = $request->input('status', 'active');

        return User::with(['roles', 'branches'])
            ->when($status !== 'all', fn ($q) => $q->where('is_active', $status === 'active'))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', '%'.$request->search.'%')
                ->orWhere('email', 'like', '%'.$request->search.'%')))
            ->when($request->filled('role'), fn ($q) => $q->role($request->role))
            ->when($request->filled('branch_id'), fn ($q) => $q->whereHas('branches', fn ($b) => $b->where('branches.id', $request->branch_id)))
            ->orderBy('name')
            ->paginate($request->integer('per_page', 25))
            ->through(fn (User $u) => (new UserResource($u))->resolve());
    }

    public function show(User $user): UserResource
    {
        return new UserResource($user->load(['roles', 'branches']));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => ['required', 'email', 'max:191'],
            'password' => ['required', 'string', 'min:8', 'max:255'],
            'roles' => ['present', 'array'],
            'roles.*' => ['string', 'distinct'],
            'branch_ids' => ['nullable', 'array'],
            'branch_ids.*' => ['integer', 'distinct'],
        ]);
        $data['email'] = strtolower(trim($data['email']));
        $this->assertEmailFree($data['email']);
        $roles = $this->resolveRoles($request->user(), $data['roles']);
        $branches = $this->resolveBranches($data['branch_ids'] ?? []);

        $user = DB::transaction(function () use ($data, $roles, $branches) {
            $user = User::create([
                'name' => trim($data['name']),
                'email' => $data['email'],
                'password' => $data['password'],
            ]);
            $user->syncRoles($roles);
            $user->branches()->sync($branches);
            Activity::log('user.created', "Added {$user->name} (".(implode(', ', $roles) ?: 'no role').')', $user);

            return $user;
        });

        return (new UserResource($user->load(['roles', 'branches'])))->response()->setStatusCode(201);
    }

    public function update(Request $request, User $user): UserResource
    {
        $actor = $request->user();
        $this->assertMayEdit($actor, $user);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:100'],
            'email' => ['sometimes', 'email', 'max:191'],
            'roles' => ['sometimes', 'array'],
            'roles.*' => ['string', 'distinct'],
            'branch_ids' => ['sometimes', 'array'],
            'branch_ids.*' => ['integer', 'distinct'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $before = [
            'name' => $user->name,
            'email' => $user->email,
            'roles' => $user->getRoleNames()->all(),
            'branches' => $user->branches->pluck('code')->all(),
            'is_active' => $user->is_active,
        ];
        $after = [];

        DB::transaction(function () use ($data, $user, $actor, &$after) {
            if (isset($data['name'])) {
                $user->name = $after['name'] = trim($data['name']);
            }
            if (isset($data['email'])) {
                $email = strtolower(trim($data['email']));
                if ($email !== $user->email) {
                    $this->assertEmailFree($email);
                }
                $user->email = $after['email'] = $email;
            }
            if (array_key_exists('roles', $data)) {
                $roles = $this->resolveRoles($actor, $data['roles']);
                if ($actor->id === $user->id && $user->isSuperAdmin() && ! in_array(User::SUPER_ADMIN, $roles, true)) {
                    throw new BusinessRuleException('You cannot remove your own super-admin role.');
                }
                $user->syncRoles($roles);
                $after['roles'] = $roles;
            }
            if (array_key_exists('branch_ids', $data)) {
                $ids = $this->resolveBranches($data['branch_ids']);
                $user->branches()->sync($ids);
                $after['branches'] = Branch::whereIn('id', $ids)->orderBy('code')->pluck('code')->all();
            }
            if (array_key_exists('is_active', $data) && $data['is_active'] !== $user->is_active) {
                if ($actor->id === $user->id) {
                    throw new BusinessRuleException('You cannot deactivate your own account.');
                }
                $user->is_active = $after['is_active'] = $data['is_active'];
            }
            $user->save();
            if (($after['is_active'] ?? null) === false) {
                $user->signOutEverywhere();
            }
        });

        $changes = Activity::diff($before, $after);
        if ($changes) {
            $deactivated = ($after['is_active'] ?? null) === false;
            Activity::log($deactivated ? 'user.deactivated' : 'user.updated', ($deactivated ? 'Deactivated ' : 'Updated ').$user->name, $user, $changes);
        }

        return new UserResource($user->fresh(['roles', 'branches']));
    }

    /** Admin password reset — the user is signed out everywhere. */
    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $this->assertMayEdit($request->user(), $user);
        $data = $request->validate(['password' => ['required', 'string', 'min:8', 'max:255', 'confirmed']]);

        DB::transaction(function () use ($user, $data) {
            $user->update(['password' => $data['password']]);
            $user->signOutEverywhere();
            Activity::log('user.password-reset', "Reset the password of {$user->name}", $user);
        });

        return response()->json(['message' => "Password reset. {$user->name} was signed out everywhere."]);
    }

    public function sessions(User $user)
    {
        return SessionResource::collection($user->refreshTokens()->active()->latest('created_at')->get());
    }

    /** Signs the user out of every device (lost phone, staff leaving). */
    public function revokeSessions(Request $request, User $user): JsonResponse
    {
        $this->assertMayEdit($request->user(), $user);
        $user->signOutEverywhere();
        Activity::log('user.signed-out', "Signed {$user->name} out of every device", $user);

        return response()->json(null, 204);
    }

    /** Only a super-admin may change a super-admin. */
    private function assertMayEdit(User $actor, User $user): void
    {
        if ($user->isSuperAdmin() && ! $actor->isSuperAdmin()) {
            abort(response()->json(['message' => 'Only a super-admin can change a super-admin.'], 403));
        }
    }

    /** @return string[] role names */
    private function resolveRoles(User $actor, array $names): array
    {
        if (in_array(User::SUPER_ADMIN, $names, true) && ! $actor->isSuperAdmin()) {
            abort(response()->json(['message' => 'Only a super-admin can grant the super-admin role.'], 403));
        }
        $known = Role::whereIn('name', $names)->pluck('name')->all();
        $missing = array_diff($names, $known);
        if ($missing) {
            throw new BusinessRuleException('Unknown role: '.implode(', ', $missing), ['roles' => ['Unknown role: '.implode(', ', $missing)]]);
        }

        return array_values($names);
    }

    /** @return int[] */
    private function resolveBranches(array $ids): array
    {
        if (Branch::whereIn('id', $ids)->count() !== count($ids)) {
            throw new BusinessRuleException('One or more branches do not exist.', ['branch_ids' => ['One or more branches do not exist.']]);
        }

        return array_values($ids);
    }

    private function assertEmailFree(string $email): void
    {
        if (User::where('email', $email)->exists()) {
            throw new BusinessRuleException('That email is already used by another account.', ['email' => ['That email is already used by another account.']]);
        }
    }
}
