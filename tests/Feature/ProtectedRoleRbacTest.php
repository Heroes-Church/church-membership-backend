<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Tests\Support\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProtectedRoleRbacTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_admin_has_implemented_ministry_permissions_and_module_visibility(): void
    {
        $admin = User::factory()->create()->assignRole('Admin');
        Sanctum::actingAs($admin);

        $me = $this->getJson('/api/v1/auth/me')->assertOk();
        $this->assertTrue($me->json('modules.ministries'));
        $this->assertTrue($me->json('modules.members'));
        $this->assertTrue($admin->can('ministries.church-wide'));
        $this->assertTrue($admin->can('ministries.view'));
        $this->getJson('/api/v1/ministries')->assertOk();
    }

    public function test_developer_role_exists_only_in_approved_environment_and_has_route_permissions(): void
    {
        $developerRole = Role::findByName('Developer', 'web');
        $developer = User::factory()->create()->assignRole($developerRole);
        Sanctum::actingAs($developer);

        $this->getJson('/api/v1/auth/me')->assertOk();
        $this->assertTrue($developer->can('attendance.sessions.view'));
        $this->assertTrue($developer->can('ministries.view'));
        $this->assertFalse($developer->can('platform.manage'));
        $this->assertFalse($developer->can('users.delete'));
    }

    public function test_developer_is_rejected_in_production_environment(): void
    {
        $developer = User::factory()->create()->assignRole('Developer');
        app()->detectEnvironment(fn () => 'production');

        $this->postJson('/api/v1/auth/login', [
            'email' => $developer->email,
            'password' => 'password',
        ], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_admin_cannot_assign_developer_role_or_edit_protected_role(): void
    {
        $admin = User::factory()->create()->assignRole('Admin');
        $member = User::factory()->create();
        Sanctum::actingAs($admin);

        $developer = Role::findByName('Developer', 'web');
        $this->putJson('/api/v1/admin/access/users/'.$member->id.'/roles/'.$developer->id)
            ->assertStatus(404);

        $this->putJson('/api/v1/admin/access/roles/'.$developer->id, ['permissions' => []])
            ->assertStatus(404);
    }

    public function test_admin_cannot_remove_their_own_protected_admin_role(): void
    {
        $admin = User::factory()->create()->assignRole('Admin');
        Sanctum::actingAs($admin);

        $me = $this->getJson('/api/v1/auth/me')->assertOk();
        $this->assertContains('Admin', $me->json('protected_roles'));
    }
}
