<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Services\UserService;
use App\Support\AuditTrail;
use App\Support\CurrentChurch;
use App\Support\FollowUpAccess;
use App\Support\RouteAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class AccessController
{
    private const FOLLOW_UP_LABELS = [
        FollowUpAccess::VIEW_STATUS => 'View attendance and follow-up status',
        FollowUpAccess::VIEW_DETAILS => 'View follow-up case details',
        FollowUpAccess::MANAGE_ASSIGNED => 'Manage assigned follow-up cases',
        FollowUpAccess::MANAGE_ALL => 'Manage all church follow-up cases',
        FollowUpAccess::MANAGE_COVERAGE => 'Certify attendance coverage',
        FollowUpAccess::REVIEW => 'Review referred follow-up cases',
    ];

    private const LABEL = ['required', 'string', 'max:60', 'regex:/^[\pL\pN][\pL\pN _-]*$/u'];

    private const STANDARD_ROLES = ['Guest', 'Member', 'Leader'];

    private const PROTECTED_ROLES = ['Admin', 'Superadmin', 'Developer'];

    public function __construct(private readonly UserService $userService) {}

    private function scoped($model, Request $request): Builder
    {
        return $model::query()->where('guard_name', 'web')
            ->where('name', 'like', RouteAccess::prefix($request->user()).'%');
    }

    private function permissions(Request $request, array $routes)
    {
        $prefixes = [];
        foreach ($routes as $route) {
            $prefixes[RouteAccess::permissionPrefix($request->user(), $route)] = $route;
        }
        $permissions = $this->scoped(Permission::class, $request)->get()->flatMap(function ($permission) use ($prefixes) {
            $split = strrpos($permission->name, ':') + 1;
            $route = $prefixes[substr($permission->name, 0, $split)] ?? null;
            return $route ? [ ['id' => $permission->id, 'label' => substr($permission->name, $split), 'route' => $route] ] : [];
        });
        if ((int) $request->user()->church_id !== app(CurrentChurch::class)->id()) {
            return $permissions;
        }

        $followUp = Permission::query()->where('guard_name', 'web')
            ->whereIn('name', array_keys(self::FOLLOW_UP_LABELS))->orderBy('name')->get()
            ->map(fn (Permission $permission) => [
                'id' => $permission->id,
                'label' => self::FOLLOW_UP_LABELS[$permission->name],
                'route' => $permission->name,
            ]);

        return $permissions->concat($followUp);
    }

    public function index(Request $request)
    {
        $routes = RouteAccess::catalog($request->user());
        $permissions = $this->permissions($request, $routes)->values();
        $permissionIds = $permissions->pluck('id')->all();
        $roles = $this->scoped(Role::class, $request)->with('permissions')->orderBy('name')->get();
        $roleIds = $roles->modelKeys();
        $members = User::query()->where('church_id', $request->user()->church_id)
            ->whereKeyNot($request->user()->id)
            ->whereDoesntHave('roles', fn (Builder $query) => $query->whereIn('name', self::PROTECTED_ROLES))
            ->with(['roles', 'permissions'])->withExists('memberProfile')->orderBy('name')->orderBy('id')->get();

        return [
            'routes' => $routes,
            'permissions' => $permissions,
            'roles' => $roles->map(fn ($role) => [
                'id' => $role->id, 'name' => $role->name, 'label' => substr(strrchr($role->name, ':'), 1),
                'permissions' => $role->permissions->modelKeys(),
                'assignable' => $this->canAssign($role, $permissionIds),
            ]),
            'standard_roles' => self::STANDARD_ROLES,
            'members' => $members->map(fn (User $member) => $this->memberAccess($member, $roleIds, $permissionIds)),
        ];
    }

    private function canAssign(Role $role, array $permissionIds): bool
    {
        return array_diff($role->permissions->modelKeys(), $permissionIds) === [];
    }

    private function memberAccess(User $member, array $roleIds, array $permissionIds): array
    {
        return [
            'id' => $member->id,
            'name' => $member->name,
            'email' => $member->email,
            'standard_roles' => $member->getRoleNames()->intersect(self::STANDARD_ROLES)->values()->all(),
            'custom_role_ids' => array_values(array_intersect($member->roles->modelKeys(), $roleIds)),
            'direct_permission_ids' => array_values(array_intersect($member->permissions->modelKeys(), $permissionIds)),
            'email_verified' => $member->email_verified_at !== null,
            'has_member_profile' => (bool) $member->member_profile_exists,
        ];
    }

    public function permission(Request $request)
    {
        $data = $request->validate(['label' => self::LABEL, 'route' => ['required', Rule::in(RouteAccess::catalog($request->user()))]]);
        $name = RouteAccess::permissionPrefix($request->user(), $data['route']).$data['label'];
        return DB::transaction(function () use ($name, $data) {
            $permission = Permission::findOrCreate($name, 'web');
            if ($permission->wasRecentlyCreated) {
                AuditTrail::record('rbac.permission_created', $permission, [], $data);
            }
            return ['id' => $permission->id];
        });
    }

    public function createRole(Request $request)
    {
        $data = $request->validate(['label' => self::LABEL]);
        $name = RouteAccess::prefix($request->user()).$data['label'];
        return DB::transaction(function () use ($name, $data) {
            $role = Role::findOrCreate($name, 'web');
            abort_unless($role->wasRecentlyCreated, 422, 'That role already exists.');
            AuditTrail::record('rbac.role_created', $role, [], $data);
            return ['id' => $role->id];
        });
    }

    public function editRole(Request $request, int $role)
    {
        $ids = $request->validate(['permissions' => ['present', 'array'], 'permissions.*' => ['integer', 'distinct']])['permissions'];
        $allowed = $this->permissions($request, RouteAccess::catalog($request->user()))->pluck('id')->all();
        abort_if(array_diff($ids, $allowed) !== [], 422, 'Select permissions available to your church.');
        return DB::transaction(function () use ($request, $role, $ids, $allowed) {
            $record = $this->scoped(Role::class, $request)->with('permissions')->lockForUpdate()->findOrFail($role);
            $current = $record->permissions->modelKeys();
            $next = array_merge(array_diff($current, $allowed), array_map('intval', $ids));
            if (array_diff($current, $next) || array_diff($next, $current)) {
                $before = $record->permissions->pluck('name')->all();
                $record->syncPermissions($next);
                AuditTrail::record('rbac.role_updated', $record, ['permissions' => $before], ['permissions' => $record->permissions->pluck('name')->all()]);
            }
            return response()->noContent();
        });
    }

    public function updateMember(Request $request, User $user): array
    {
        $data = $request->validate([
            'standard_role' => ['sometimes', 'required', 'string', Rule::in(self::STANDARD_ROLES)],
            'membership_class_attended' => ['exclude_unless:standard_role,Member', 'required', 'accepted'],
            'custom_role_ids' => ['sometimes', 'array', 'list'],
            'custom_role_ids.*' => ['integer', 'distinct'],
            'direct_permission_ids' => ['sometimes', 'array', 'list'],
            'direct_permission_ids.*' => ['integer', 'distinct'],
        ]);

        return DB::transaction(function () use ($request, $user, $data) {
            $target = $this->lockMember($request, $user);
            $roles = $this->scoped(Role::class, $request)->with('permissions')->get();
            $roleIds = $roles->modelKeys();
            $permissionIds = $this->permissions($request, RouteAccess::catalog($request->user()))->pluck('id')->all();
            $currentRoles = $target->roles->modelKeys();

            $nextRoles = $currentRoles;
            if (isset($data['standard_role'])) {
                $this->userService->ensureRoleEligibility($target, $data['standard_role']);
                $standardRoles = Role::query()->where('guard_name', 'web')->whereIn('name', self::STANDARD_ROLES)
                    ->pluck('id', 'name');
                abort_unless($standardRoles->has($data['standard_role']), 422, 'That main role is unavailable.');
                $nextRoles = array_merge(array_diff($nextRoles, $standardRoles->all()), [$standardRoles[$data['standard_role']]]);
            }
            if (isset($data['custom_role_ids'])) {
                $ids = array_map('intval', $data['custom_role_ids']);
                $additions = array_diff($ids, $nextRoles);
                $permittedRoles = $roles->filter(fn (Role $role) => $this->canAssign($role, $permissionIds));
                abort_if(array_diff($ids, $roleIds) || array_diff($additions, $permittedRoles->modelKeys()), 422, 'Select roles available for you to assign.');
                $nextRoles = array_merge(array_diff($nextRoles, $roleIds), $ids);
            }

            $currentPermissions = $target->permissions->modelKeys();
            $nextPermissions = $currentPermissions;
            if (isset($data['direct_permission_ids'])) {
                $ids = array_map('intval', $data['direct_permission_ids']);
                abort_if(array_diff($ids, $permissionIds), 422, 'Select permissions available to your church.');
                $nextPermissions = array_merge(array_diff($currentPermissions, $permissionIds), $ids);
            }

            $rolesChanged = array_diff($currentRoles, $nextRoles) || array_diff($nextRoles, $currentRoles);
            $permissionsChanged = array_diff($currentPermissions, $nextPermissions) || array_diff($nextPermissions, $currentPermissions);
            if ($rolesChanged) {
                $before = $target->getRoleNames()->all();
                $target->syncRoles($nextRoles);
                AuditTrail::record('user.role_changed', $target, ['roles' => $before], ['roles' => $target->getRoleNames()->all()]);
            }
            if ($permissionsChanged) {
                $before = $target->permissions->pluck('name')->all();
                $target->syncPermissions($nextPermissions);
                AuditTrail::record('user.permissions_changed', $target, ['permissions' => $before], ['permissions' => $target->permissions->pluck('name')->all()]);
            }
            if ($rolesChanged || $permissionsChanged) {
                $target->tokens()->delete();
            }

            return $this->memberAccess($target, $roleIds, $permissionIds);
        });
    }

    public function assign(Request $request, User $user, int $role)
    {
        return $this->membership($request, $user, $role, true);
    }

    public function unassign(Request $request, User $user, int $role)
    {
        return $this->membership($request, $user, $role, false);
    }

    private function membership(Request $request, User $user, int $role, bool $add)
    {
        return DB::transaction(function () use ($request, $user, $role, $add) {
            $target = $this->lockMember($request, $user);
            $record = $this->scoped(Role::class, $request)->findOrFail($role);
            if ($target->hasRole($record) !== $add) {
                $before = $target->getRoleNames()->all();
                if ($add) {
                    $allowed = $this->permissions($request, RouteAccess::catalog($request->user()))->pluck('id')->all();
                    abort_unless($this->canAssign($record, $allowed), 422, 'Select a role available for you to assign.');
                    $target->assignRole($record);
                } else {
                    $target->removeRole($record);
                }
                AuditTrail::record('user.role_changed', $target, ['roles' => $before], ['roles' => $target->getRoleNames()->all()]);
                $target->tokens()->delete();
            }
            return response()->noContent();
        });
    }

    private function lockMember(Request $request, User $user): User
    {
        $target = User::where('church_id', $request->user()->church_id)
            ->withExists('memberProfile')->lockForUpdate()->findOrFail($user->id);
        abort_if($target->is($request->user()) || $target->hasAnyRole(self::PROTECTED_ROLES), 403, 'This account is protected.');

        return $target;
    }
}
