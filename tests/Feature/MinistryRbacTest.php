<?php

namespace Tests\Feature;

use App\Models\Church;
use App\Models\MemberProfile;
use App\Models\Ministry;
use App\Models\User;
use App\Support\MinistryAccess;
use Tests\Support\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MinistryRbacTest extends TestCase
{
    use RefreshDatabase;

    public function test_scoped_roles_enforce_action_ministry_and_delegation_boundaries(): void
    {
        $a = Ministry::factory()->create();
        $b = Ministry::factory()->create();
        $c = Ministry::factory()->create();
        $admin = User::factory()->create()->assignRole(Role::findOrCreate('Admin', 'web'));
        Permission::findOrCreate('roles.manage', 'web');
        $admin->givePermissionTo('roles.manage', MinistryAccess::CHURCH_WIDE, 'ministries.leaders.assign',
            'ministries.leaders.view', 'ministries.view', 'ministries.members.assign', 'ministries.members.view',
            'ministries.members.remove', 'ministries.interests.create');
        $limitedAdmin = User::factory()->create()->assignRole('Admin')->givePermissionTo('roles.manage');
        $leader = User::factory()->create();
        $participant = User::factory()->create()->assignRole(Role::findOrCreate('Guest', 'web'));
        $guestProfile = MemberProfile::factory()->create(['user_id' => $participant->id, 'first_name' => 'GuestFixture']);
        $verifiedMember = User::factory()->create()->assignRole(Role::findOrCreate('Member', 'web'));
        $activeStatus = \App\Models\MemberStatus::create(['code' => 'active', 'name' => 'Active']);
        $member = MemberProfile::factory()->create(['user_id' => $verifiedMember->id, 'member_status_id' => $activeStatus->id]);
        $inactiveAccount = User::factory()->create(['is_active' => false]);
        $inactiveProfile = MemberProfile::factory()->create(['user_id' => $inactiveAccount->id]);
        $foreignChurch = Church::create(['name' => 'Other ministry church', 'slug' => 'ministry-scope-other']);
        $foreignUser = User::factory()->create(['church_id' => $foreignChurch->id]);
        $foreignMinistry = $foreignChurch->ministries()->create(['name' => 'Other team']);
        $prefix = 'church:'.$admin->church_id.':';
        $manage = Role::findOrCreate($prefix.'Team manager', 'web')->givePermissionTo('ministries.view', 'ministries.members.assign');
        $read = Role::findOrCreate($prefix.'Team reader', 'web')->givePermissionTo('ministries.view', 'ministries.members.view');
        $extra = Role::findOrCreate($prefix.'Team editor', 'web')->givePermissionTo('ministries.update');
        $foreignRole = Role::findOrCreate('church:'.$foreignChurch->id.':Team reader', 'web')->givePermissionTo('ministries.view');
        $base = '/api/v1/ministries';
        $scope = "$base/$a->id/role-assignments";
        $grant = ['user_id' => $leader->id, 'role_id' => $manage->id];

        Sanctum::actingAs($limitedAdmin);
        $this->postJson($scope, $grant)->assertForbidden();
        $this->getJson($base)->assertForbidden();
        Sanctum::actingAs($admin);
        $this->getJson("$base/$foreignMinistry->id")->assertNotFound();
        $this->postJson($scope, ['user_id' => $foreignUser->id] + $grant)->assertNotFound();
        $this->postJson($scope, ['role_id' => $foreignRole->id] + $grant)->assertNotFound();
        $this->postJson($scope, ['role_id' => $extra->id] + $grant)->assertUnprocessable();
        $this->postJson($scope, ['user_id' => $admin->id] + $grant)->assertForbidden();
        $this->postJson($scope, ['user_id' => $participant->id] + $grant)->assertUnprocessable();
        $this->postJson("$base/$a->id/members", ['member_id' => $guestProfile->id, 'joined_at' => today()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('member_id');
        $this->postJson("$base/$a->id/interests", ['member_id' => $guestProfile->id, 'expressed_at' => today()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('member_id');
        $this->getJson("$base/$a->id/eligible-members?q=GuestFixture")->assertOk()->assertJsonPath('data', []);
        $this->postJson("$base/$a->id/members", ['member_id' => $inactiveProfile->id, 'joined_at' => today()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('member_id');
        $historical = $a->participations()->create(['member_id' => $guestProfile->id, 'joined_at' => '2025-01-01']);
        $this->assertDatabaseHas('member_ministries', ['id' => $historical->id, 'left_at' => null]);
        $catalog = collect($this->getJson('/api/v1/admin/access')->assertOk()->json('permissions'))->keyBy('route');
        $this->assertTrue($catalog->has('ministries.members.assign'));
        $this->assertFalse($catalog->has(MinistryAccess::CHURCH_WIDE));
        $this->assertFalse($catalog->has('ministries.update'));
        $this->postJson('/api/v1/admin/access/permissions', ['label' => 'Fake', 'route' => 'ministries.fake'])->assertUnprocessable();
        $id = $this->postJson($scope, $grant)->assertCreated()->json('data.id');
        $this->postJson($scope, $grant)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson("$base/$b->id/role-assignments", ['role_id' => $read->id] + $grant)->assertCreated();
        $this->getJson($scope)->assertOk()->assertJsonPath('total', 1);
        $options = $this->getJson($scope.'/options?q='.rawurlencode(substr($leader->name, 0, 5)))->assertOk()->json('data');
        $this->assertContains($leader->id, array_column($options['users'], 'id'));
        $this->assertEqualsCanonicalizing([$manage->id, $read->id], array_column($options['roles'], 'id'));
        $this->assertFalse($leader->fresh()->hasRole($manage));

        Sanctum::actingAs($leader);
        $this->getJson($base)->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('can_access_ministries', true);
        $this->getJson("$base/$a->id")->assertOk()->assertJsonFragment(['ministries.members.assign' => true, 'ministries.leaders.assign' => false]);
        $this->getJson("$base/$b->id")->assertOk()->assertJsonFragment(['ministries.members.assign' => false, 'ministries.members.view' => true]);
        $this->getJson("$base/$a->id/eligible-members?q=".rawurlencode($member->first_name))->assertOk()
            ->assertJsonPath('data.0.id', $member->id)->assertJsonMissingPath('data.0.email');
        $this->getJson("$base/$b->id/eligible-members?q=Example")->assertForbidden();
        $this->getJson($scope.'/options?q=Example')->assertForbidden();
        $this->getJson("$base/$c->id")->assertForbidden();
        $this->getJson("$base/$b->id/members")->assertOk();
        $payload = ['member_id' => $member->id, 'joined_at' => today()->toDateString()];
        $participation = $this->postJson("$base/$a->id/members", $payload)->assertCreated()->json('data.id');
        $this->postJson("$base/$b->id/members", $payload)->assertForbidden();
        $this->postJson($scope, $grant)->assertForbidden();
        $this->postJson('/api/v1/admin/access/permissions', ['label' => 'Fake', 'route' => 'ministries.fake'])->assertForbidden();

        $participant->givePermissionTo(MinistryAccess::CHURCH_WIDE, 'ministries.view');
        \App\Models\MinistryRoleAssignment::create([
            'ministry_id' => $a->id, 'user_id' => $participant->id, 'role_id' => $manage->id,
        ]);
        Sanctum::actingAs($participant->fresh());
        $this->getJson($base)->assertForbidden();
        $this->getJson("$base/$a->id/members")->assertForbidden();
        $this->postJson("$base/$a->id/members", $payload)->assertForbidden();

        Sanctum::actingAs($admin);
        $this->putJson('/api/v1/admin/access/roles/'.$manage->id, ['permissions' => [$catalog['ministries.view']['id']]])->assertNoContent();
        Sanctum::actingAs($leader);
        $this->postJson("$base/$a->id/members", $payload)->assertForbidden();
        $this->getJson("$base/$a->id")->assertOk()->assertJsonFragment(['ministries.members.assign' => false]);
        Sanctum::actingAs($admin);
        $this->deleteJson("$base/$b->id/role-assignments/$id")->assertNotFound();
        $a->update(['is_active' => false]);
        $this->postJson($scope, $grant)->assertConflict();
        $this->deleteJson("$scope/$id")->assertNoContent();
        $this->deleteJson("$base/$a->id/members/$participation")->assertNoContent();
        $this->assertSame(today()->toDateString(), $a->participations()->findOrFail($participation)->left_at->toDateString());
        $this->assertDatabaseHas('member_ministries', ['id' => $historical->id, 'left_at' => null]);
        Sanctum::actingAs($leader);
        $this->getJson("$base/$a->id")->assertForbidden();
        $this->getJson("$base/$b->id")->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'ministry.authorization_assigned', 'subject_id' => $id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ministry.authorization_revoked', 'subject_id' => $id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'rbac.role_updated', 'subject_id' => $manage->id]);
    }
}
