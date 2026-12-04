<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MinistryRoleAssignment;
use App\Models\Ministry;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\MinistryAccess;
use App\Support\RouteAccess;
use App\Support\RoleAdministration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

class MinistryRoleAssignmentController extends Controller
{
    public function options(Request $request, int $ministry)
    {
        abort_unless(Ministry::query()->findOrFail($ministry)->is_active, 409, 'This ministry is inactive.');
        $actor = $request->user();
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:120']]);
        $pattern = '%'.strtr($data['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $users = User::query()->whereKeyNot($actor->id)->where('is_active', true)
            ->whereNotNull('email_verified_at')->whereNull('activation_pending_at')
            ->whereDoesntHave('roles', fn ($roles) => $roles->where('name', 'Guest')->where('guard_name', 'web'))
            ->whereDoesntHave('memberProfile', fn ($profile) => $profile->whereNotNull('archived_at'))
            ->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
            ->orderBy('name')->orderBy('id')->limit(20)->get(['id', 'name']);
        $roles = Role::query()->where('guard_name', 'web')->where('name', 'like', RouteAccess::prefix($actor).'%')
            ->with('permissions')->orderBy('name')->get()->filter(fn (Role $role) => $this->delegable($actor, $role));
        return ['data' => ['users' => $users, 'roles' => $roles->map(fn (Role $role) => [
            'id' => $role->id, 'name' => substr($role->name, strlen(RouteAccess::prefix($actor))),
        ])->values()]];
    }

    private function delegable(User $actor, Role $role): bool
    {
        $permissions = $role->permissions->pluck('name');
        $scopable = array_diff(array_keys(MinistryAccess::LABELS), ['ministries.create', 'ministries.leaders.assign']);
        return !RoleAdministration::reservedLabel(substr(strrchr($role->name, ':'), 1))
            && $permissions->isNotEmpty() && $permissions->diff($scopable)->isEmpty()
            && !$permissions->contains(fn (string $permission) => !MinistryAccess::churchWide($actor, $permission));
    }

    public function index(Request $request, int $ministry)
    {
        $filters = $request->validate(['per_page' => ['sometimes', 'integer', 'between:1,100']]);
        return MinistryRoleAssignment::query()->where('ministry_id', $ministry)
            ->with(['account:id,name', 'role.permissions'])->orderBy('id')
            ->paginate($filters['per_page'] ?? 15)->withQueryString()
            ->through(fn (MinistryRoleAssignment $row) => [
                ...$row->only(['id', 'ministry_id', 'user_id', 'role_id', 'created_at']),
                'user_name' => $row->account?->name,
                'role_name' => substr($row->role->name, strlen(RouteAccess::prefix($request->user()))),
                'can_revoke' => MinistryAccess::canDelegate($request->user()) && $this->canRevoke($request->user(), $row->role),
            ]);
    }

    private function canRevoke(User $actor, Role $role): bool
    {
        return !$role->permissions->pluck('name')->intersect(array_keys(MinistryAccess::LABELS))
            ->contains(fn (string $ability) => !MinistryAccess::churchWide($actor, $ability));
    }

    public function store(Request $request, int $ministry)
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'min:1'],
            'role_id' => ['required', 'integer', 'min:1'],
        ]);
        return DB::transaction(function () use ($request, $ministry, $data) {
            $actor = $request->user();
            abort_unless(Ministry::query()->lockForUpdate()->findOrFail($ministry)->is_active, 409, 'This ministry is inactive.');
            $role = Role::query()->where('guard_name', 'web')->where('name', 'like', RouteAccess::prefix($actor).'%')
                ->lockForUpdate()->findOrFail($data['role_id']);
            $target = User::query()->lockForUpdate()->findOrFail($data['user_id']);
            abort_if($target->is($actor), 403, 'You cannot grant yourself ministry access.');
            abort_unless(MinistryAccess::eligible($target), 422, 'Select an active, verified, activated account in this church that is not classified as Guest.');
            abort_unless($this->delegable($actor, $role),
                422, 'Select a custom role with ministry permissions you can delegate.');
            MinistryAccess::validateDependencies($role->permissions->pluck('name')->all());
            $assignment = MinistryRoleAssignment::query()->firstOrCreate(['ministry_id' => $ministry] + $data);
            if ($assignment->wasRecentlyCreated) {
                AuditTrail::record('ministry.authorization_assigned', $assignment, [], $assignment->only(['ministry_id', 'user_id', 'role_id']));
            }
            return response()->json(['data' => $assignment], $assignment->wasRecentlyCreated ? 201 : 200);
        }, 3);
    }

    public function destroy(Request $request, int $ministry, int $scope)
    {
        DB::transaction(function () use ($request, $ministry, $scope): void {
            $assignment = MinistryRoleAssignment::query()->where('ministry_id', $ministry)->lockForUpdate()->findOrFail($scope);
            $role = Role::query()->lockForUpdate()->findOrFail($assignment->role_id);
            abort_unless($this->canRevoke($request->user(), $role), 403);
            AuditTrail::record('ministry.authorization_revoked', $assignment, $assignment->only(['ministry_id', 'user_id', 'role_id']), []);
            $assignment->delete();
        }, 3);
        return response()->noContent();
    }
}
