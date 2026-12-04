<?php

namespace Tests\Feature;

use App\Models\Ministry;
use App\Models\MinistryRoleAssignment;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class RoleAdministrationBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/admin/access';

    public function test_explicit_custom_administrator_can_manage_ordinary_roles_within_its_boundary(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $actor = User::factory()->create();
        $target = User::factory()->create();
        $prefix = 'church:'.$actor->church_id.':';
        $delegated = Role::findOrCreate($prefix.'Role manager', 'web')->givePermissionTo('roles.manage', 'members.view');
        $actor->assignRole($delegated);
        $scope = \App\Support\RouteAccess::permissionPrefix($actor, 'GET api/v1/members/records');
        $alias = \Spatie\Permission\Models\Permission::findOrCreate($scope.'Directory access', 'web');
        $privileged = Role::findOrCreate($prefix.'Sensitive', 'web')->givePermissionTo('roles.manage');

        Sanctum::actingAs($actor);
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('modules.access_management', true);
        $this->getJson(self::BASE)->assertOk()->assertJsonPath('standard_roles', []);
        $this->postJson(self::BASE.'/roles', ['label' => 'Super Admin'])->assertUnprocessable();
        $created = $this->postJson(self::BASE.'/roles', ['label' => 'Directory reader'])->assertOk()->json('id');
        $this->putJson(self::BASE.'/roles/'.$delegated->id, ['permissions' => [$alias->id]])->assertForbidden();
        $this->putJson(self::BASE.'/roles/'.$created, ['permissions' => [$alias->id]])->assertNoContent();
        $this->putJson(self::BASE.'/users/'.$target->id.'/roles/'.$created)->assertNoContent();
        $this->putJson(self::BASE.'/users/'.$target->id.'/roles/'.$privileged->id)->assertUnprocessable();
        $this->putJson(self::BASE.'/users/'.$actor->id.'/roles/'.$created)->assertForbidden();
        $this->patchJson(self::BASE.'/users/'.$target->id, ['standard_role' => 'Guest'])->assertForbidden();
        $this->patchJson('/api/v1/users/'.$target->id.'/role', ['role' => 'Guest'])->assertForbidden();
        $this->deleteJson(self::BASE.'/users/'.$target->id.'/roles/'.$created)->assertNoContent();
        $this->assertFalse($target->fresh()->hasRole(Role::findById($created, 'web')));

        Sanctum::actingAs($target->fresh());
        $this->getJson(self::BASE)->assertForbidden();
    }

    public function test_role_edits_enforce_dependencies_and_do_not_expand_existing_ministry_bindings(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $actor = User::factory()->create()->assignRole('Admin');
        $leader = User::factory()->create();
        $role = Role::findOrCreate('church:'.$actor->church_id.':Reader', 'web')->givePermissionTo('ministries.view');
        $ministry = Ministry::factory()->create();
        $binding = MinistryRoleAssignment::create([
            'ministry_id' => $ministry->id, 'user_id' => $leader->id, 'role_id' => $role->id,
        ]);
        Sanctum::actingAs($actor);

        $permissions = collect($this->getJson(self::BASE)->assertOk()->json('permissions'))->pluck('id', 'route');
        $edit = self::BASE.'/roles/'.$role->id;
        $this->putJson($edit, ['permissions' => [$permissions['ministries.view'], $permissions['ministries.members.view']]])
            ->assertUnprocessable()->assertJsonValidationErrors('permissions');
        $fresh = Role::findOrCreate('church:'.$actor->church_id.':Unbound', 'web');
        $this->putJson(self::BASE.'/roles/'.$fresh->id, ['permissions' => [$permissions['ministries.members.update']]])
            ->assertUnprocessable()->assertJsonPath('errors.permissions.0', 'ministries.members.update requires ministries.members.view.');
        $this->putJson($edit, ['permissions' => []])->assertNoContent();
        $this->putJson($edit, ['permissions' => []])->assertNoContent();
        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'rbac.role_updated', 'actor_user_id' => $actor->id, 'subject_id' => $role->id]);
        $this->assertSame([$binding->id], json_decode(\Illuminate\Support\Facades\DB::table('audit_logs')->value('changes'), true)['after']['ministry_assignment_ids']);
        Sanctum::actingAs($leader);
        $this->getJson('/api/v1/ministries')->assertForbidden();
    }
}
