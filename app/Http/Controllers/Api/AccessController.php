<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Models\MinistryRoleAssignment;
use App\Services\UserService;
use App\Support\AuditTrail;
use App\Support\FollowUpAccess;
use App\Support\LighthouseAccess;
use App\Support\MembershipEnrollmentAccess;
use App\Support\MinistryAccess;
use App\Support\RouteAccess;
use App\Support\RoleAdministration;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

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

    private const ATTENDANCE_LABELS = [
        'attendance.sessions.view' => 'View attendance sessions',
        'attendance.sessions.manage' => 'Open and close attendance sessions',
        'attendance.check-in.record' => 'Resolve credentials and record attendance',
        'attendance.visitors.register' => 'Assist visitor attendance registration',
        'attendance.records.correct' => 'Correct attendance records',
        'attendance.credentials.issue' => 'Issue or retrieve attendance credentials',
        'attendance.credentials.revoke' => 'Replace or revoke attendance credentials',
        'attendance.reports.view' => 'View attendance reports and summaries',
    ];

    private const LABEL = ['required', 'string', 'max:60', 'regex:/^[\pL\pN][\pL\pN _-]*$/u'];

    private const STANDARD_ROLES = ['Guest', 'Member', 'Leader'];

    private const PROTECTED_ROLES = ['Admin', 'Superadmin', 'Developer'];

    private static function isProtectedRole(Role $role): bool
    {
        return RoleAdministration::reservedLabel(substr(strrchr(':'.$role->name, ':'), 1));
    }

    public function __construct(private readonly UserService $userService) {}

    private function routes(User $actor): array
    {
        $routes = RouteAccess::catalog($actor);

        return $actor->hasRole('Admin', 'web') ? $routes : array_values(array_intersect($routes, [
            'GET api/v1/members',
            'GET api/v1/members/records',
        ]));
    }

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
        if (!$request->user()->hasRole('Admin', 'web')) {
            return $permissions;
        }

        $labels = self::FOLLOW_UP_LABELS + self::ATTENDANCE_LABELS
            + LighthouseAccess::LABELS
            + MembershipEnrollmentAccess::LABELS
            + MembershipEnrollmentAccess::MANAGEMENT_LABELS
            + MembershipEnrollmentAccess::IDENTITY_LABELS;
        if (MinistryAccess::canDelegate($request->user())) {
            $labels += array_filter(MinistryAccess::LABELS, fn ($ability) => $request->user()->can($ability), ARRAY_FILTER_USE_KEY);
        }
        $preset = Permission::query()->where('guard_name', 'web')
            ->whereIn('name', array_keys($labels))->orderBy('name')->get()
            ->map(fn (Permission $permission) => [
                'id' => $permission->id,
                'label' => $labels[$permission->name],
                'route' => $permission->name,
            ]);

        return $permissions->concat($preset);
    }

    public function index(Request $request)
    {
        $routes = $this->routes($request->user());
        $permissions = $this->permissions($request, $routes)->values();
        $permissionIds = $permissions->pluck('id')->all();
        $roles = $this->scoped(Role::class, $request)->with('permissions')->orderBy('name')->get();
        $roleIds = $roles->modelKeys();
        $boundRoles = Schema::hasTable('ministry_role_assignments')
            ? MinistryRoleAssignment::withoutGlobalScopes()->whereIn('role_id', $roleIds)
                ->distinct()->pluck('role_id')->all()
            : [];
        $ownRoles = $request->user()->roles->modelKeys();
        $roleOptions = $roles->map(function ($role) use ($request, $permissionIds, $boundRoles, $ownRoles) {
            $editable = !self::isProtectedRole($role)
                && ($request->user()->hasRole('Admin', 'web') || $this->canAssign($role, $permissionIds));
            $additionsAllowed = !in_array($role->id, $boundRoles) && !in_array($role->id, $ownRoles);

            return [
                'id' => $role->id, 'name' => $role->name, 'label' => substr(strrchr($role->name, ':'), 1),
                'permissions' => $role->permissions->modelKeys(),
                'assignable' => $this->canAssign($role, $permissionIds),
                'editable' => $editable,
                'additions_allowed' => $additionsAllowed,
                'deletable' => $editable && $additionsAllowed,
            ];
        })->values();
        if ($request->user()->hasRole('Admin', 'web')) {
            $systemRoleNames = ['Admin', ...self::STANDARD_ROLES];
            $systemPermissionLabels = self::FOLLOW_UP_LABELS + self::ATTENDANCE_LABELS
                + MembershipEnrollmentAccess::LABELS
                + MembershipEnrollmentAccess::MANAGEMENT_LABELS
                + MembershipEnrollmentAccess::IDENTITY_LABELS
                + MinistryAccess::LABELS + [
                    'members.view' => 'View the member directory',
                    'members.create' => 'Add members',
                    'members.update' => 'Update member profiles',
                    'members.archive' => 'Archive members',
                    'members.restore' => 'Restore members',
                    'users.view' => 'View user accounts',
                    'users.create' => 'Add user accounts',
                    'users.update' => 'Update user accounts',
                    'users.delete' => 'Delete user accounts',
                    'family-groups.view' => 'View family groups',
                    'family-groups.manage' => 'Manage family groups',
                    'settings.manage' => 'Manage church settings',
                    'attendance.manage' => 'Manage attendance',
                    'roles.manage' => 'Manage roles and permissions',
                    MinistryAccess::CHURCH_WIDE => 'Manage church-wide ministry access',
                    'profile.view-own' => 'View your own profile',
                    'profile.update-own' => 'Update your own profile',
                ];
            $systemRoles = Role::query()->where('guard_name', 'web')->whereIn('name', $systemRoleNames)
                ->with('permissions')->get()->keyBy('name');
            $systemRoleOptions = collect();
            foreach ($systemRoleNames as $systemRoleName) {
                $systemRole = $systemRoles->get($systemRoleName);
                if (!$systemRole) {
                    continue;
                }
                $systemPermissions = $systemRole->permissions->sortBy('name')->values();
                $systemRoleOptions->push([
                    'id' => $systemRole->id,
                    'name' => $systemRole->name,
                    'label' => $systemRole->name,
                    'permissions' => $systemPermissions->modelKeys(),
                    'permission_details' => $systemPermissions->map(fn (Permission $permission) => [
                        'id' => $permission->id,
                        'label' => $systemPermissionLabels[$permission->name]
                            ?? substr($permission->name, strrpos('.'.$permission->name, '.')),
                        'route' => $permission->name,
                    ])->all(),
                    'assignable' => false,
                    'editable' => false,
                    'additions_allowed' => false,
                    'deletable' => false,
                    'system' => true,
                ]);
            }
            $roleOptions = $systemRoleOptions->concat($roleOptions);
        }
        $members = User::query()->where('church_id', $request->user()->church_id)
            ->whereKeyNot($request->user()->id)
            ->whereDoesntHave('roles', fn (Builder $query) => $query->whereIn('name', self::PROTECTED_ROLES))
            ->with(['roles', 'permissions'])->withExists('memberProfile')->orderBy('name')->orderBy('id')->get();

        return [
            'routes' => $routes,
            'permissions' => $permissions,
            'roles' => $roleOptions,
            'standard_roles' => $request->user()->hasRole('Admin', 'web') ? self::STANDARD_ROLES : [],
            'members' => $members->map(fn (User $member) => $this->memberAccess($member, $roleIds, $permissionIds)),
        ];
    }

    private function canAssign(Role $role, array $permissionIds): bool
    {
        return !self::isProtectedRole($role) && array_diff($role->permissions->modelKeys(), $permissionIds) === [];
    }

    private function memberAccess(User $member, array $roleIds, array $permissionIds): array
    {
        return [
            'id' => $member->id,
            'name' => $member->name,
            'email' => $member->email,
            'account_status' => $member->activation_pending_at
                ? 'pending'
                : (! $member->is_active ? 'inactive' : ($member->email_verified_at ? 'active' : 'unverified')),
            'joined_at' => $member->created_at?->toISOString(),
            'standard_roles' => $member->getRoleNames()->intersect(self::STANDARD_ROLES)->values()->all(),
            'custom_role_ids' => array_values(array_intersect($member->roles->modelKeys(), $roleIds)),
            'direct_permission_ids' => array_values(array_intersect($member->permissions->modelKeys(), $permissionIds)),
            'email_verified' => $member->email_verified_at !== null,
            'has_member_profile' => (bool) $member->member_profile_exists,
        ];
    }

    public function permission(Request $request)
    {
        $data = $request->validate(['label' => self::LABEL, 'route' => ['required', Rule::in($this->routes($request->user()))]]);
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
        if (RoleAdministration::reservedLabel($data['label'])) {
            throw ValidationException::withMessages(['label' => 'Choose a label distinct from built-in roles.']);
        }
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
        $allowed = $this->permissions($request, $this->routes($request->user()))->pluck('id')->all();
        abort_if(array_diff($ids, $allowed) !== [], 422, 'Select permissions available to your church.');
        return DB::transaction(function () use ($request, $role, $ids, $allowed) {
            $record = $this->scoped(Role::class, $request)->with('permissions')->lockForUpdate()->findOrFail($role);
            abort_if(self::isProtectedRole($record), 403, 'Protected system roles cannot be modified through church administration.');
            abort_unless($request->user()->hasRole('Admin', 'web') || $this->canAssign($record, $allowed),
                403, 'This role contains grants outside your administration boundary.');
            $current = $record->permissions->modelKeys();
            $next = array_merge(array_diff($current, $allowed), array_map('intval', $ids));
            if (array_diff($current, $next) || array_diff($next, $current)) {
                $before = $record->permissions->pluck('name')->all();
                $after = Permission::query()->whereIn('id', $next)->pluck('name')->all();
                $added = array_diff($after, $before);
                $actor = $request->user();
                $bindings = MinistryRoleAssignment::withoutGlobalScopes()->where('role_id', $record->id)->get();
                $holders = $record->users()->withoutGlobalScopes();
                abort_if($bindings->contains(fn ($binding) => (int) $binding->church_id !== (int) $actor->church_id)
                    || (clone $holders)->where('users.church_id', '!=', $actor->church_id)->exists(),
                    403, 'A role with assignments in another church cannot be edited.');
                abort_if($added !== [] && ((clone $holders)->whereKey($actor->id)->exists()
                    || $bindings->contains(fn ($binding) => (int) $binding->user_id === (int) $actor->id)),
                    403, 'You cannot add permissions to a role assigned to your account.');
                if ($added !== [] && $bindings->isNotEmpty()) {
                    throw ValidationException::withMessages(['permissions' => 'This role is assigned to ministries. Create a separate role and delegate it explicitly to add permissions.']);
                }
                MinistryAccess::validateDependencies($after, $before);
                $record->syncPermissions($next);
                AuditTrail::record('rbac.role_updated', $record, ['permissions' => $before], [
                    'permissions' => $after, 'ministry_assignment_ids' => $bindings->modelKeys(),
                    'ministry_ids' => $bindings->pluck('ministry_id')->unique()->values()->all(),
                ]);
            }
            return response()->noContent();
        });
    }

    public function deleteRole(Request $request, int $role)
    {
        $allowed = $this->permissions($request, $this->routes($request->user()))->pluck('id')->all();

        return DB::transaction(function () use ($request, $role, $allowed) {
            $record = $this->scoped(Role::class, $request)->with('permissions')->lockForUpdate()->findOrFail($role);
            abort_if(self::isProtectedRole($record), 403, 'Protected system roles cannot be deleted through church administration.');
            abort_unless(
                $request->user()->hasRole('Admin', 'web') || $this->canAssign($record, $allowed),
                403,
                'This role contains grants outside your administration boundary.',
            );

            $actor = $request->user();
            $bindings = Schema::hasTable('ministry_role_assignments')
                ? MinistryRoleAssignment::withoutGlobalScopes()->where('role_id', $record->id)->get()
                : collect();
            $holdersQuery = $record->users()->withoutGlobalScopes();

            abort_if(
                $bindings->contains(fn ($binding) => (int) $binding->church_id !== (int) $actor->church_id)
                    || (clone $holdersQuery)->where('users.church_id', '!=', $actor->church_id)->exists(),
                403,
                'A role with assignments in another church cannot be deleted.',
            );
            abort_if(
                (clone $holdersQuery)->whereKey($actor->id)->exists()
                    || $bindings->contains(fn ($binding) => (int) $binding->user_id === (int) $actor->id),
                403,
                'You cannot delete a role assigned to your own account.',
            );
            abort_if(
                $bindings->isNotEmpty(),
                409,
                'Remove this role from all ministry assignments before deleting it.',
            );

            $holders = (clone $holdersQuery)->lockForUpdate()->get();
            $affectedUserIds = $holders->modelKeys();
            $permissions = $record->permissions->pluck('name')->all();
            $label = substr(strrchr($record->name, ':'), 1);

            foreach ($holders as $holder) {
                $holder->tokens()->delete();
            }

            AuditTrail::record('rbac.role_deleted', $record, [
                'label' => $label,
                'permissions' => $permissions,
                'affected_user_ids' => $affectedUserIds,
            ], []);

            $record->users()->detach();
            $record->syncPermissions([]);
            $record->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();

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
            $roles = $this->scoped(Role::class, $request)->with('permissions')->orderBy('id')->lockForUpdate()->get();
            $roleIds = $roles->modelKeys();
            $permissionIds = $this->permissions($request, $this->routes($request->user()))->pluck('id')->all();
            $currentRoles = $target->roles->modelKeys();

            $nextRoles = $currentRoles;
            if (isset($data['standard_role'])) {
                abort_unless($request->user()->hasRole('Admin', 'web'), 403, 'Main account roles require protected administration.');
                $this->userService->ensureRoleEligibility($target, $data['standard_role']);
                $standardRoles = Role::query()->where('guard_name', 'web')->whereIn('name', self::STANDARD_ROLES)
                    ->pluck('id', 'name');
                abort_unless($standardRoles->has($data['standard_role']), 422, 'That main role is unavailable.');
                $nextRoles = array_merge(array_diff($nextRoles, $standardRoles->all()), [$standardRoles[$data['standard_role']]]);
            }
            if (isset($data['custom_role_ids'])) {
                $ids = array_map('intval', $data['custom_role_ids']);
                $additions = array_diff($ids, $nextRoles);
                $permittedRoles = $roles->filter(fn (Role $role) =>
                    ! self::isProtectedRole($role) && $this->canAssign($role, $permissionIds)
                );
                abort_if(array_diff($ids, $roleIds) || array_diff($additions, $permittedRoles->modelKeys()), 422, 'Select roles available for you to assign.');
                $nextRoles = array_merge(array_diff($nextRoles, $permittedRoles->modelKeys()), $ids);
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
            $record = $this->scoped(Role::class, $request)->lockForUpdate()->findOrFail($role);
            if ($target->hasRole($record) !== $add) {
                $allowed = $this->permissions($request, $this->routes($request->user()))->pluck('id')->all();
                abort_unless($this->canAssign($record, $allowed), 422, 'Select a role you are authorized to manage.');
                $before = $target->getRoleNames()->all();
                if ($add) {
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
        abort_if($target->activation_pending_at, 409, 'Wait for the visitor to activate this account before changing access.');
        abort_if($target->is($request->user()) || $target->hasAnyRole(self::PROTECTED_ROLES), 403, 'This account is protected.');

        return $target;
    }
}
