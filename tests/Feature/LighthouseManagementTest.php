<?php

namespace Tests\Feature;

use App\Models\CommunityGroup;
use App\Models\CommunityGroupMember;
use App\Models\MemberProfile;
use App\Models\User;
use App\Support\LighthouseAccess;
use Database\Seeders\RolePermissionSeeder;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class LighthouseManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Admin');
    }

    public function test_admin_can_create_list_update_and_toggle_lighthouse_status(): void
    {
        $leader = MemberProfile::query()->create([
            'first_name' => 'Grace',
            'last_name' => 'Santos',
            'email' => 'grace@example.test',
        ]);
        MemberProfile::query()->create([
            'first_name' => 'Unassigned',
            'last_name' => 'Member',
            'email' => 'unassigned@example.test',
        ]);

        $created = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/lighthouses', [
                'name' => 'Lighthouse North',
                'description' => 'North Quezon City small group.',
                'schedule' => 'Fridays, 7:00 PM',
                'area' => 'Quezon City',
                'leader_member_id' => $leader->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Lighthouse North')
            ->assertJsonPath('data.schedule', 'Fridays, 7:00 PM')
            ->assertJsonPath('data.area', 'Quezon City')
            ->assertJsonPath('data.leader_member_id', $leader->id)
            ->json('data');

        $this->assertDatabaseHas('community_group_members', [
            'community_group_id' => $created['id'],
            'member_id' => $leader->id,
            'role' => 'Leader',
            'left_at' => null,
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/lighthouses?q=Quezon&status=active')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.active_members_count', 1)
            ->assertJsonPath('summary.active_lighthouses', 1)
            ->assertJsonPath('summary.connected_members', 1)
            ->assertJsonPath('summary.active_members', 2)
            ->assertJsonPath('summary.unassigned_members', 1);

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/lighthouses/{$created['id']}", [
                'name' => 'Lighthouse North QC',
                'schedule' => 'Saturdays, 5:00 PM',
                'area' => 'Fairview, QC',
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Lighthouse North QC')
            ->assertJsonPath('data.schedule', 'Saturdays, 5:00 PM')
            ->assertJsonPath('data.area', 'Fairview, QC');

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/lighthouses/{$created['id']}/status", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/lighthouses?status=inactive')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/lighthouses/{$created['id']}/status", ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('data.is_active', true);
    }

    public function test_roster_management_enforces_active_members_and_soft_removes(): void
    {
        $group = CommunityGroup::query()->create([
            'name' => 'Lighthouse East',
            'schedule' => 'Wednesdays, 7:30 PM',
            'area' => 'Pasig',
            'is_active' => true,
        ]);

        $activeMember = MemberProfile::query()->create([
            'first_name' => 'Daniel',
            'last_name' => 'Cruz',
            'email' => 'daniel@example.test',
        ]);
        $archivedMember = MemberProfile::query()->create([
            'first_name' => 'Old',
            'last_name' => 'Record',
            'email' => 'old@example.test',
        ]);
        $archivedMember->forceFill(['archived_at' => now()])->save();

        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/lighthouses/{$group->id}/eligible-members")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $activeMember->id);

        $membershipId = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/lighthouses/{$group->id}/members", [
                'member_id' => $activeMember->id,
                'role' => 'Member',
            ])
            ->assertCreated()
            ->json('data.id');

        // Duplicate rejected
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/lighthouses/{$group->id}/members", [
                'member_id' => $activeMember->id,
                'role' => 'Member',
            ])
            ->assertStatus(409);

        // Archived member rejected
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/lighthouses/{$group->id}/members", [
                'member_id' => $archivedMember->id,
                'role' => 'Member',
            ])
            ->assertStatus(409);

        // Promote to Leader updates group.leader_member_id
        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/lighthouses/{$group->id}/members/{$membershipId}", [
                'role' => 'Leader',
            ])
            ->assertOk()
            ->assertJsonPath('data.role', 'Leader');

        $this->assertSame($activeMember->id, $group->fresh()->leader_member_id);

        // Soft-remove sets left_at and clears leader_member_id
        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson("/api/v1/lighthouses/{$group->id}/members/{$membershipId}")
            ->assertOk();

        $membership = CommunityGroupMember::query()->findOrFail($membershipId);
        $this->assertNotNull($membership->left_at);
        $this->assertNull($group->fresh()->leader_member_id);
    }

    public function test_publish_announcement_and_my_lighthouse_privacy_and_unassigned_fallback(): void
    {
        $group = CommunityGroup::query()->create([
            'name' => 'Lighthouse South',
            'description' => 'Fellowship in Alabang.',
            'schedule' => 'Thursdays, 7:00 PM',
            'area' => 'Muntinlupa',
            'is_active' => true,
        ]);

        $memberUser = User::factory()->create()->assignRole('Member');
        $memberProfile = MemberProfile::query()->create([
            'user_id' => $memberUser->id,
            'first_name' => 'Hannah',
            'last_name' => 'Reyes',
            'email' => 'hannah-private@example.test',
            'phone' => '09171234567',
        ]);
        CommunityGroupMember::query()->create([
            'community_group_id' => $group->id,
            'member_id' => $memberProfile->id,
            'role' => 'Leader',
            'joined_at' => now(),
        ]);
        $group->update(['leader_member_id' => $memberProfile->id]);

        $gatheringTime = now()->addDays(4)->format('Y-m-d\TH:i');
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/lighthouses/{$group->id}/announcements", [
                'title' => 'Thursday Prayer & Study',
                'body' => 'We will read Romans 8 together.',
                'confirmed_gathering_at' => $gatheringTime,
            ])
            ->assertCreated();

        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/lighthouses/{$group->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data.announcements')
            ->assertJsonPath('data.announcements.0.title', 'Thursday Prayer & Study');

        // Assigned member gets live data with first-name-only roster (no email/phone/last_name)
        $myResponse = $this->actingAs($memberUser, 'sanctum')
            ->getJson('/api/v1/my/lighthouse')
            ->assertOk()
            ->assertJsonPath('groups.0.name', 'Lighthouse South')
            ->assertJsonPath('groups.0.schedule', 'Thursdays, 7:00 PM')
            ->assertJsonPath('groups.0.area', 'Muntinlupa')
            ->assertJsonPath('gathering.title', 'Thursday Prayer & Study')
            ->assertJsonCount(1, 'announcements')
            ->assertJsonCount(1, 'roster')
            ->assertJsonPath('roster.0.first_name', 'Hannah')
            ->assertJsonCount(0, 'available_groups')
            ->json();

        $this->assertArrayNotHasKey('email', $myResponse['roster'][0]);
        $this->assertArrayNotHasKey('phone', $myResponse['roster'][0]);
        $this->assertArrayNotHasKey('last_name', $myResponse['roster'][0]);

        // Unassigned member receives available_groups
        $unassignedUser = User::factory()->create()->assignRole('Member');
        MemberProfile::query()->create([
            'user_id' => $unassignedUser->id,
            'first_name' => 'Luke',
            'last_name' => 'Tan',
            'email' => $unassignedUser->email,
        ]);

        $this->actingAs($unassignedUser, 'sanctum')
            ->getJson('/api/v1/my/lighthouse')
            ->assertOk()
            ->assertJsonCount(0, 'groups')
            ->assertJsonCount(0, 'roster')
            ->assertJsonCount(1, 'available_groups')
            ->assertJsonPath('available_groups.0.name', 'Lighthouse South');
    }

    public function test_rbac_enforces_lighthouse_permissions_and_exposes_module_and_catalog(): void
    {
        $member = User::factory()->create()->assignRole('Member');

        $this->actingAs($member, 'sanctum')
            ->getJson('/api/v1/lighthouses')
            ->assertForbidden();

        $this->actingAs($member, 'sanctum')
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('modules.lighthouses', false);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('modules.lighthouses', true);

        $accessResponse = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/access')
            ->assertOk()
            ->json('permissions');

        $names = collect($accessResponse)->pluck('route')->all();
        foreach (array_keys(LighthouseAccess::LABELS) as $permission) {
            $this->assertContains($permission, $names);
        }
    }

    public function test_member_join_request_approval_decline_and_withdraw_flows(): void
    {
        $group = CommunityGroup::query()->create([
            'name' => 'Lighthouse Central',
            'schedule' => 'Fridays, 7:00 PM',
            'area' => 'Makati',
            'is_active' => true,
        ]);

        $memberA = User::factory()->create()->assignRole('Member');
        $profileA = MemberProfile::query()->create([
            'user_id' => $memberA->id,
            'first_name' => 'Noah',
            'last_name' => 'Lim',
            'email' => $memberA->email,
        ]);

        $memberB = User::factory()->create()->assignRole('Member');
        MemberProfile::query()->create([
            'user_id' => $memberB->id,
            'first_name' => 'Chloe',
            'last_name' => 'Dy',
            'email' => $memberB->email,
        ]);

        // Member A submits join request
        $reqAId = $this->actingAs($memberA, 'sanctum')
            ->postJson('/api/v1/my/lighthouse/join-requests', [
                'community_group_id' => $group->id,
                'notes' => 'Would love to join!',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->json('data.id');

        // Duplicate pending request rejected with 409
        $this->actingAs($memberA, 'sanctum')
            ->postJson('/api/v1/my/lighthouse/join-requests', [
                'community_group_id' => $group->id,
            ])
            ->assertStatus(409);

        // /my/lighthouse reflects pending_join_request_group_ids
        $this->actingAs($memberA, 'sanctum')
            ->getJson('/api/v1/my/lighthouse')
            ->assertOk()
            ->assertJsonPath('pending_join_request_group_ids.0', $group->id);

        // Admin sees pending count in list & detail
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/lighthouses')
            ->assertOk()
            ->assertJsonPath('summary.pending_join_requests', 1)
            ->assertJsonPath('data.0.pending_join_requests_count', 1);

        // Admin approves Member A -> auto-added to roster
        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/lighthouses/{$group->id}/join-requests/{$reqAId}", [
                'decision' => 'approve',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertDatabaseHas('community_group_members', [
            'community_group_id' => $group->id,
            'member_id' => $profileA->id,
            'role' => 'Member',
            'left_at' => null,
        ]);

        // Already-member join request rejected with 409
        $this->actingAs($memberA, 'sanctum')
            ->postJson('/api/v1/my/lighthouse/join-requests', [
                'community_group_id' => $group->id,
            ])
            ->assertStatus(409);

        // Member B submits and withdraws, then re-submits and gets declined by admin
        $reqB1 = $this->actingAs($memberB, 'sanctum')
            ->postJson('/api/v1/my/lighthouse/join-requests', ['community_group_id' => $group->id])
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($memberB, 'sanctum')
            ->patchJson("/api/v1/my/lighthouse/join-requests/{$reqB1}/withdraw")
            ->assertOk()
            ->assertJsonPath('data.status', 'withdrawn');

        $reqB2 = $this->actingAs($memberB, 'sanctum')
            ->postJson('/api/v1/my/lighthouse/join-requests', ['community_group_id' => $group->id])
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/lighthouses/{$group->id}/join-requests/{$reqB2}", [
                'decision' => 'decline',
                'review_notes' => 'Group is at capacity; try Lighthouse North.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'declined');
    }

    public function test_member_gathering_rsvp_persists_and_aggregates_in_admin_detail(): void
    {
        $group = CommunityGroup::query()->create([
            'name' => 'Lighthouse West',
            'is_active' => true,
        ]);

        $member1 = User::factory()->create()->assignRole('Member');
        $profile1 = MemberProfile::query()->create([
            'user_id' => $member1->id,
            'first_name' => 'Ruth',
            'last_name' => 'Go',
            'email' => $member1->email,
        ]);
        CommunityGroupMember::query()->create([
            'community_group_id' => $group->id,
            'member_id' => $profile1->id,
            'role' => 'Member',
            'joined_at' => now(),
        ]);

        $member2 = User::factory()->create()->assignRole('Member');
        $profile2 = MemberProfile::query()->create([
            'user_id' => $member2->id,
            'first_name' => 'Mark',
            'last_name' => 'Sy',
            'email' => $member2->email,
        ]);
        CommunityGroupMember::query()->create([
            'community_group_id' => $group->id,
            'member_id' => $profile2->id,
            'role' => 'Member',
            'joined_at' => now(),
        ]);

        $gatheringId = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/lighthouses/{$group->id}/announcements", [
                'title' => 'Friday Worship Night',
                'body' => 'Join us for worship and prayer.',
                'confirmed_gathering_at' => now()->addDays(3)->format('Y-m-d\TH:i'),
            ])
            ->assertCreated()
            ->json('data.id');

        // Member 1 RSVPs going, then updates to cant_make_it, then back to going
        $this->actingAs($member1, 'sanctum')
            ->postJson('/api/v1/my/lighthouse/rsvp', [
                'gathering_id' => $gatheringId,
                'status' => 'going',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'going');

        // Member 2 RSVPs cant_make_it
        $this->actingAs($member2, 'sanctum')
            ->postJson('/api/v1/my/lighthouse/rsvp', [
                'gathering_id' => $gatheringId,
                'status' => 'cant_make_it',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'cant_make_it');

        // Persisted in GET /api/v1/my/lighthouse
        $this->actingAs($member1, 'sanctum')
            ->getJson('/api/v1/my/lighthouse')
            ->assertOk()
            ->assertJsonPath('rsvp', 'going');

        // Aggregated in Admin detail view
        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/lighthouses/{$group->id}")
            ->assertOk()
            ->assertJsonPath('data.upcoming_gathering.rsvp_summary.going', 1)
            ->assertJsonPath('data.upcoming_gathering.rsvp_summary.cant_make_it', 1);
    }
}
