<?php

namespace Tests\Feature;

use App\Models\Church;
use App\Models\MemberProfile;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class MemberRecordCrudTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    private function makeAdmin(): User
    {
        return User::factory()->create()->assignRole('Admin');
    }

    public function test_search_matches_supported_fields_before_pagination_and_retains_links(): void
    {
        $account = User::factory()->create(['email' => 'elena.fixture@example.test']);
        $member = $account->memberProfile()->create([
            'first_name' => 'Elena', 'middle_name' => 'Maria', 'last_name' => 'Rivera',
            'phone_number' => '+639187654321', 'city_municipality' => 'Quezon City',
        ]);
        $second = MemberProfile::query()->create([
            'first_name' => 'Second', 'last_name' => 'Fixture', 'email' => 'owner_10%1@example.test',
        ]);
        foreach (range('A', 'P') as $suffix) {
            MemberProfile::query()->create(['first_name' => 'Filler', 'last_name' => "Fixture $suffix"]);
        }

        $base = '/api/v1/members/records';
        $this->actingAs($this->makeAdmin(), 'sanctum')->getJson($base)
            ->assertOk()->assertJsonMissing(['id' => $member->id])->assertJsonPath('meta.total', 18);
        foreach (['eLe RiVe', 'elena maria rivera', '#'.$member->id,
            'ELENA.FIXTURE@', '876543', 'QUEZON CITY'] as $q) {
            $this->getJson($base.'?'.http_build_query(['q' => $q]))
                ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $member->id);
        }
        $this->getJson($base.'?q='.$member->id)->assertOk()->assertJsonFragment(['id' => $member->id]);
        $this->getJson($base.'?q='.rawurlencode('_10%1'))->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $second->id);
        $this->getJson($base.'?q=%25')->assertOk()->assertJsonPath('meta.total', 1);
        $page = $this->getJson($base.'?q=fixture&include=all')->assertOk()
            ->assertJsonPath('meta.total', 18)->assertJsonCount(15, 'data');
        $this->assertStringContainsString('q=fixture', $page->json('links.next'));
        $this->assertStringContainsString('include=all', $page->json('links.next'));
        $this->getJson($page->json('links.next'))->assertOk()->assertJsonCount(3, 'data');
        $this->getJson($base.'?q=')->assertOk()->assertJsonPath('meta.total', 18);
        $this->getJson($base.'?q[]=elena')->assertUnprocessable()->assertJsonValidationErrors('q');
        $this->getJson($base.'?q='.str_repeat('a', 121))->assertUnprocessable()->assertJsonValidationErrors('q');
    }

    public function test_search_composes_with_church_scope_and_archive_authorization(): void
    {
        $active = MemberProfile::query()->create(['first_name' => 'Scope', 'last_name' => 'Fixture']);
        $archived = MemberProfile::query()->create(['first_name' => 'Scope', 'last_name' => 'Fixture']);
        $archived->forceFill(['archived_at' => now()])->save();
        $otherChurch = Church::query()->create(['name' => 'Other Church', 'slug' => 'other-search-church']);
        MemberProfile::query()->forceCreate([
            'church_id' => $otherChurch->id, 'first_name' => 'Scope', 'last_name' => 'Fixture',
        ]);
        $base = '/api/v1/members/records?q=scope';

        $this->actingAs($this->makeAdmin(), 'sanctum')->getJson($base)->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $active->id);
        $this->getJson($base.'&archived=1')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $archived->id);
        $this->getJson($base.'&include=all')->assertOk()->assertJsonPath('meta.total', 2);

        $viewer = User::factory()->create()->givePermissionTo('members.view');
        $this->actingAs($viewer, 'sanctum')->getJson($base.'&archived=1')->assertForbidden();
        $this->getJson($base.'&attendance_status=follow_up_due')->assertForbidden();
        $this->actingAs(User::factory()->create(), 'sanctum')->getJson($base)->assertForbidden();
    }

    public function test_record_index_matches_before_legacy_user_route(): void
    {
        $this->actingAs($this->makeAdmin(), 'sanctum')
            ->getJson('/api/v1/members/records')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 0);
    }

    public function test_admin_can_create_profile_without_granting_member_role(): void
    {
        $admin = $this->makeAdmin();

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/members/records', [
                'email' => 'new-record@example.com',
                'first_name' => 'New',
                'last_name' => 'Record',
                'date_of_birth' => '2000-01-01',
                'phone_number' => '+639171234567',
                'gender' => 'Prefer not to say',
            ])
            ->assertCreated();

        $profile = MemberProfile::query()->findOrFail($response->json('data.id'));
        $this->assertNull($profile->user);
        $this->assertSame('new-record@example.com', $profile->email);
        $this->assertDatabaseHas('audit_logs', ['action' => 'member.created', 'subject_id' => $profile->id]);

        $this->getJson('/api/v1/members/records')
            ->assertOk()
            ->assertJsonPath('data.0.id', $profile->id);

        $this->getJson("/api/v1/members/records/{$profile->id}")
            ->assertOk()
            ->assertJsonPath('data.phone_number', '+639171234567');
    }

    public function test_duplicate_user_or_profile_is_rejected(): void
    {
        $admin = $this->makeAdmin();
        $user = User::factory()->create(['email' => 'duplicate@example.com'])->assignRole('Member');
        $user->memberProfile()->create([
            'first_name' => 'Duplicate',
            'last_name' => 'Member',
            'date_of_birth' => '2000-01-01',
            'phone_number' => '+639171234567',
            'gender' => 'Male',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/members/records', [
                'user_id' => $user->id,
                'first_name' => 'Duplicate',
                'last_name' => 'Member',
                'date_of_birth' => '2000-01-01',
                'phone_number' => '+639171234567',
                'gender' => 'Male',
            ])
            ->assertConflict();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/members/records', [
                'email' => 'duplicate@example.com',
                'first_name' => 'Duplicate',
                'last_name' => 'Member',
                'date_of_birth' => '2000-01-01',
                'phone_number' => '+639171234567',
                'gender' => 'Male',
            ])
            ->assertUnprocessable();
    }

    public function test_update_archive_restore_and_audit_work(): void
    {
        $admin = $this->makeAdmin();
        $user = User::factory()->create()->assignRole('Member');
        $user->createToken('existing-session');
        $profile = $user->memberProfile()->create([
            'first_name' => 'Old',
            'last_name' => 'Name',
            'date_of_birth' => '2000-01-01',
            'phone_number' => '+639171234567',
            'gender' => 'Male',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/members/records/{$profile->id}", [
                'first_name' => 'Updated',
                'city_municipality' => 'Taguig',
                'phone_number' => '+639179876543',
            ])
            ->assertOk()
            ->assertJsonPath('data.phone_number', '+639179876543');

        $this->assertSame('Updated', $profile->fresh()->first_name);
        $this->assertSame('Taguig', $profile->fresh()->city_municipality);
        $this->assertSame('+639179876543', $profile->fresh()->phone_number);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/members/records/{$profile->id}/archive", [
                'reason' => 'Requested archive',
            ])
            ->assertOk();

        $this->assertNotNull($profile->fresh()->archived_at);
        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertSame(0, $user->tokens()->count());
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'This account is deactivated.');

        $this->getJson('/api/v1/members/records')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->getJson('/api/v1/members/records?archived=1')
            ->assertOk()
            ->assertJsonPath('data.0.id', $profile->id)
            ->assertJsonPath('data.0.archive_reason', 'Requested archive');

        $this->patchJson("/api/v1/members/records/{$profile->id}", ['first_name' => 'Blocked'])
            ->assertConflict();

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/members/records/{$profile->id}/restore")
            ->assertOk();

        $this->assertNull($profile->fresh()->archived_at);
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()
            ->assertJsonStructure(['token']);
        $this->getJson('/api/v1/members/records?archived=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->getJson('/api/v1/members/records')
            ->assertOk()
            ->assertJsonPath('data.0.id', $profile->id)
            ->assertJsonPath('data.0.first_name', 'Updated');
        $this->assertDatabaseHas('audit_logs', ['action' => 'member.updated', 'subject_id' => $profile->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'member.archived', 'subject_id' => $profile->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'member.restored', 'subject_id' => $profile->id]);
    }

    public function test_unconfigured_permissions_receive_403(): void
    {
        $member = User::factory()->create()->assignRole('Member');
        $profile = $member->memberProfile()->create([
            'first_name' => 'Member',
            'last_name' => 'Only',
            'date_of_birth' => '2000-01-01',
            'phone_number' => '+639171234567',
            'gender' => 'Female',
        ]);

        $this->actingAs($member, 'sanctum')
            ->postJson('/api/v1/members/records', [
                'email' => 'forbidden@example.com',
                'first_name' => 'Forbidden',
                'last_name' => 'Create',
                'date_of_birth' => '2000-01-01',
                'phone_number' => '+639171234567',
                'gender' => 'Male',
            ])
            ->assertForbidden();

        $this->actingAs($member, 'sanctum')
            ->patchJson("/api/v1/members/records/{$profile->id}", ['first_name' => 'Forbidden'])
            ->assertForbidden();

        $this->actingAs($member, 'sanctum')
            ->patchJson("/api/v1/members/records/{$profile->id}/archive", ['reason' => 'Forbidden'])
            ->assertForbidden();

        $this->patchJson("/api/v1/members/records/{$profile->id}/restore")
            ->assertForbidden();
    }

    public function test_validation_errors_are_returned(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/members/records', [])
            ->assertUnprocessable();

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/v1/members/records/999999/archive', [])
            ->assertNotFound();
    }

    public function test_admin_can_classify_unclassified_member_account_as_active_member(): void
    {
        $admin = $this->makeAdmin();
        $guestAccount = User::factory()->create(['email' => 'already.member@example.com'])->assignRole('Guest');
        $profile = $guestAccount->memberProfile()->create([
            'first_name' => 'Existing',
            'last_name' => 'Member',
            'date_of_birth' => '1995-05-15',
            'phone_number' => '+639171234567',
            'gender' => 'Female',
        ]);

        $this->assertSame('unclassified', $profile->membershipStatus?->code);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/members/records/{$profile->id}", ['membership_status' => 'invalid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('membership_status');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/members/records/{$profile->id}", ['membership_status' => 'active'])
            ->assertOk()
            ->assertJsonPath('data.membership_status.code', 'active')
            ->assertJsonPath('data.membership_status.name', 'Active');

        $guestAccount->refresh();
        $profile->refresh();

        $this->assertTrue($guestAccount->hasRole('Member'));
        $this->assertFalse($guestAccount->hasRole('Guest'));
        $this->assertNotNull($profile->date_joined);
        $this->assertNotNull($profile->attendanceIdentity);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.role_changed', 'subject_id' => $guestAccount->id]);
    }

    public function test_admin_can_batch_issue_replace_and_revoke_digital_ids(): void
    {
        $admin = $this->makeAdmin();
        $first = MemberProfile::query()->create(['first_name' => 'Batch', 'last_name' => 'One']);
        $second = MemberProfile::query()->create(['first_name' => 'Batch', 'last_name' => 'Two']);

        $unauthorized = User::factory()->create();
        $this->actingAs($unauthorized, 'sanctum')
            ->postJson('/api/v1/attendance/credentials/batch', [
                'action' => 'issue',
                'member_ids' => [$first->id],
            ])
            ->assertForbidden();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/attendance/credentials/batch', [
                'action' => 'issue',
                'member_ids' => [$first->id, $second->id],
            ])
            ->assertOk()
            ->assertJsonPath('data.succeeded', 2)
            ->assertJsonPath('data.skipped', 0)
            ->assertJsonPath('data.failed', 0);

        $this->getJson("/api/v1/members/records/{$first->id}")
            ->assertOk()
            ->assertJsonPath('data.digital_id_status', 'active');

        $this->postJson('/api/v1/attendance/credentials/batch', [
            'action' => 'issue',
            'member_ids' => [$first->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.succeeded', 0)
            ->assertJsonPath('data.skipped', 1);

        $this->postJson('/api/v1/attendance/credentials/batch', [
            'action' => 'replace',
            'member_ids' => [$first->id, $second->id],
            'reason' => 'Annual rotation',
        ])
            ->assertOk()
            ->assertJsonPath('data.succeeded', 2);

        $this->postJson('/api/v1/attendance/credentials/batch', [
            'action' => 'revoke',
            'member_ids' => [$first->id, $second->id],
            'reason' => 'Deactivated credentials',
        ])
            ->assertOk()
            ->assertJsonPath('data.succeeded', 2);

        $this->getJson("/api/v1/members/records/{$first->id}")
            ->assertOk()
            ->assertJsonPath('data.digital_id_status', 'revoked');
    }
}
