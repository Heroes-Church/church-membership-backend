<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\FollowUpAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AdminRouteAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_follow_up_permissions_are_discoverable_and_assignable_through_custom_roles(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create()->assignRole('Admin');
        $staff = User::factory()->create()->givePermissionTo('profile.view-own');
        $member = $staff->memberProfile()->create(['first_name' => 'Fixture', 'last_name' => 'Member']);
        $base = '/api/v1/admin/access';
        Sanctum::actingAs($admin);

        $catalog = collect($this->getJson($base)->assertOk()->json('permissions'))->keyBy('route');
        foreach (FollowUpAccess::PERMISSIONS as $ability) {
            $this->assertTrue($catalog->has($ability));
            $this->assertFalse($admin->can($ability));
        }
        $view = $this->postJson("$base/permissions", [
            'label' => 'Read records', 'route' => 'GET api/v1/members/records',
        ])->assertOk()->json('id');
        $role = $this->postJson("$base/roles", ['label' => 'Follow-up monitor'])->assertOk()->json('id');
        $this->putJson("$base/roles/$role", ['permissions' => [$view, $catalog[FollowUpAccess::VIEW_STATUS]['id']]])
            ->assertNoContent();
        $this->putJson("$base/users/$staff->id/roles/$role")->assertNoContent();
        $this->assertTrue($staff->fresh()->hasDirectPermission('profile.view-own'));

        Sanctum::actingAs($staff->fresh());
        $me = $this->getJson('/api/v1/auth/me')->assertOk()->json('effective_permissions');
        $this->assertContains(FollowUpAccess::VIEW_STATUS, $me);
        $this->assertNotContains(FollowUpAccess::MANAGE_ALL, $me);
        $this->getJson('/api/v1/members/records?include_follow_up=1')->assertOk();
        $this->getJson("/api/v1/members/records/$member->id/attendance-summary")->assertOk();
        $this->postJson("/api/v1/members/records/$member->id/follow-ups")->assertForbidden();
        $this->getJson('/api/v1/member-follow-ups')->assertForbidden();
        $this->getJson($base)->assertForbidden();
    }

    public function test_custom_permission_applies_only_to_the_selected_endpoint(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $admin->assignRole('Admin');
        $member->assignRole('Member');
        $access = '/api/v1/admin/access';
        Sanctum::actingAs($admin);
        $permission = $this->postJson("$access/permissions", [
            'label' => 'Read roster', 'route' => 'GET api/v1/members',
        ])->assertOk()->json('id');
        $this->postJson("$access/permissions", [
            'label' => 'Unsupported', 'route' => 'GET api/v1/inventory',
        ])->assertUnprocessable();
        $role = $this->postJson("$access/roles", ['label' => 'Roster reader'])->assertOk()->json('id');
        $this->putJson("$access/roles/$role", ['permissions' => [$permission]])->assertNoContent();
        $assignment = "$access/users/$member->id/roles/$role";
        $this->putJson($assignment)->assertNoContent();
        $this->assertTrue($member->fresh()->hasRole('Member'));
        Sanctum::actingAs($member->fresh());
        $this->getJson('/api/v1/members')->assertOk();
        $this->getJson("/api/v1/members/$member->id")->assertForbidden();
        $this->getJson($access)->assertForbidden();
        Sanctum::actingAs($admin->fresh());
        $this->deleteJson($assignment)->assertNoContent();
        Sanctum::actingAs($member->fresh());
        $this->getJson('/api/v1/members')->assertForbidden();
        $this->assertDatabaseHas('audit_logs', ['action' => 'rbac.permission_created']);
    }

    public function test_admin_can_update_existing_member_roles_and_direct_permissions_together(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create()->assignRole('Admin');
        $guest = User::factory()->create()->assignRole('Guest');
        $guest->givePermissionTo('profile.view-own');
        $guest->memberProfile()->create([
            'first_name' => 'Juan', 'last_name' => 'Dela Cruz', 'date_of_birth' => '2000-05-10',
            'phone_number' => '+639171234567', 'gender' => 'Male', 'province' => 'Metro Manila',
            'city_municipality' => 'Taguig', 'barangay' => 'Fort Bonifacio', 'street_address' => 'Sample Street',
            'zip_code' => '1630',
        ]);
        $token = $guest->createToken('Before access edit')->accessToken;

        Sanctum::actingAs($admin);
        $access = '/api/v1/admin/access';
        $memberAccess = "$access/users/$guest->id";
        $role = $this->postJson("$access/roles", ['label' => 'Roster reader'])->assertOk()->json('id');
        $permission = $this->postJson("$access/permissions", [
            'label' => 'Read roster', 'route' => 'GET api/v1/members',
        ])->assertOk()->json('id');
        $this->putJson("$access/roles/$role", ['permissions' => [$permission]])->assertNoContent();

        $this->patchJson($memberAccess, [
            'standard_role' => 'Member', 'custom_role_ids' => [$role], 'direct_permission_ids' => [$permission],
        ])->assertUnprocessable()->assertJsonValidationErrors('membership_class_attended');

        $this->patchJson($memberAccess, [
            'standard_role' => 'Member', 'membership_class_attended' => true,
            'custom_role_ids' => [$role], 'direct_permission_ids' => [$permission],
        ])->assertOk()->assertJsonPath('standard_roles', ['Member'])
            ->assertJsonPath('custom_role_ids', [$role])->assertJsonPath('direct_permission_ids', [$permission]);
        $this->assertModelMissing($token);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.role_changed', 'subject_id' => $guest->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.permissions_changed', 'subject_id' => $guest->id]);
        $this->getJson($access)->assertOk()->assertJsonCount(1, 'members')
            ->assertJsonPath('members.0.standard_roles', ['Member'])
            ->assertJsonPath('members.0.direct_permission_ids', [$permission]);

        Sanctum::actingAs($guest->fresh());
        $this->getJson('/api/v1/members')->assertOk();
        $this->patchJson($memberAccess, ['direct_permission_ids' => []])->assertForbidden();

        Sanctum::actingAs($admin->fresh());
        $this->patchJson($memberAccess, ['custom_role_ids' => []])->assertOk()
            ->assertJsonPath('custom_role_ids', [])->assertJsonPath('direct_permission_ids', [$permission]);
        Sanctum::actingAs($guest->fresh());
        $this->getJson('/api/v1/members')->assertOk();

        Sanctum::actingAs($admin->fresh());
        $this->patchJson($memberAccess, ['direct_permission_ids' => []])->assertOk()
            ->assertJsonPath('standard_roles', ['Member'])->assertJsonPath('direct_permission_ids', []);
        $this->assertTrue($guest->fresh()->hasDirectPermission('profile.view-own'));
        Sanctum::actingAs($guest->fresh());
        $this->getJson('/api/v1/members')->assertForbidden();
    }

    public function test_member_access_updates_respect_role_eligibility_and_permission_scope(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create()->assignRole('Admin');
        $otherAdmin = User::factory()->create()->assignRole('Admin');
        $guest = User::factory()->unverified()->create()->assignRole('Guest');
        $users = '/api/v1/admin/access/users';

        Sanctum::actingAs($admin);
        $this->patchJson("$users/$admin->id", ['custom_role_ids' => []])->assertForbidden();
        $this->patchJson("$users/$otherAdmin->id", ['direct_permission_ids' => []])->assertForbidden();
        $this->patchJson("$users/$guest->id", ['standard_role' => 'Admin'])->assertUnprocessable();
        $this->patchJson("$users/$guest->id", ['standard_role' => 'Leader'])->assertUnprocessable()
            ->assertJsonPath('message', 'Email verification is required.');

        $guest->forceFill(['email_verified_at' => now()])->save();
        $this->patchJson("$users/$guest->id", ['standard_role' => 'Leader'])->assertUnprocessable()
            ->assertJsonPath('message', 'A member profile is required.');

        $globalPermission = Permission::findByName('roles.manage', 'web');
        $this->patchJson("$users/$guest->id", [
            'direct_permission_ids' => [$globalPermission->id],
        ])->assertUnprocessable();
        $this->assertFalse($guest->fresh()->hasDirectPermission($globalPermission));
    }
}
