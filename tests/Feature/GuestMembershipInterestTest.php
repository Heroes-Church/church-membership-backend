<?php

namespace Tests\Feature;

use App\Models\MemberProfile;
use App\Models\MemberStatus;
use App\Models\User;
use App\Models\VisitorProfile;
use App\Support\MembershipEnrollmentAccess as Access;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class GuestMembershipInterestTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private User $reviewer;
    private User $guest;
    private VisitorProfile $visitor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->staff = User::factory()->create()->givePermissionTo(array_keys(Access::LABELS));
        $this->reviewer = User::factory()->create()->givePermissionTo([Access::REVIEW, Access::DECIDE]);
        $this->guest = User::factory()->create(['name' => 'Guest Seeker'])->assignRole('Guest');
        $this->visitor = VisitorProfile::recordRegistration($this->guest, now());
    }

    private function workflow(): array
    {
        $church = ['church_id' => $this->staff->church_id];
        $revision = DB::table('membership_workflow_revisions')->insertGetId($church + [
            'label' => 'Church Membership Policy',
            'active' => true,
            'approved_at' => now(),
            'approved_by' => $this->staff->id,
            'allows_pause' => true,
            'allows_withdrawal' => true,
        ]);
        $first = DB::table('membership_process_stages')->insertGetId($church + [
            'revision_id' => $revision,
            'label' => 'Orientation',
            'code' => 'orientation',
            'position' => 10,
            'allows_referral' => true,
        ]);
        $requirement = DB::table('membership_stage_requirements')->insertGetId($church + [
            'stage_id' => $first,
            'code' => 'attend_class',
            'label' => 'Attend Orientation Class',
        ]);
        config(['membership-enrollment.enabled' => true]);

        return [$first, $requirement];
    }

    public function test_guest_can_express_and_withdraw_interest_and_track_enrollment_progress(): void
    {
        [$stageId, $requirementId] = $this->workflow();

        // Initial guest dashboard shows one-click interest eligibility and active workflow stages
        $this->actingAs($this->guest, 'sanctum')
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('guest', true)
            ->assertJsonPath('membership_journey.can_express_interest', true)
            ->assertJsonPath('membership_journey.willingness', null)
            ->assertJsonPath('membership_journey.process_stages', ['Orientation'])
            ->assertJsonPath('membership_journey.enrollment', null);

        // Express interest
        $this->postJson('/api/v1/my-membership/willingness', [
            'willing' => true,
            'note' => 'Free after Sunday service',
        ])
            ->assertCreated()
            ->assertJsonPath('data.willing', true);

        $audit = DB::table('audit_logs')->where('action', 'membership_workflow.willingness_recorded')->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('Free after Sunday service', $audit->changes);

        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('membership_journey.willingness.willing', true);

        // Withdraw interest
        $this->postJson('/api/v1/my-membership/willingness', ['willing' => false])
            ->assertCreated()
            ->assertJsonPath('data.willing', false);

        // Re-express interest so staff can enroll
        $this->postJson('/api/v1/my-membership/willingness', ['willing' => true])
            ->assertCreated();

        $this->visitor->refresh();
        $this->assertNotNull($this->visitor->willingness_event_id);

        // Staff sees visitor as eligible and enrolls them
        $this->actingAs($this->staff, 'sanctum');
        $this->getJson("/api/v1/visitors/{$this->visitor->id}")
            ->assertOk()
            ->assertJsonPath('data.eligibility.can_enroll', true);

        $enrollmentId = $this->postJson("/api/v1/visitors/{$this->visitor->id}/enrollments", [
            'willingness_event_id' => $this->visitor->willingness_event_id,
        ])->assertCreated()->json('data.id');

        // Verify a requirement
        $this->postJson("/api/v1/membership-enrollments/{$enrollmentId}/verifications", [
            'requirement_id' => $requirementId,
            'result' => 'verified',
            'note' => 'Private staff note',
        ])->assertCreated();

        // Guest sees live enrollment progress & verified milestone, and cannot re-submit willingness while enrolled
        $this->actingAs($this->guest, 'sanctum');
        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('membership_journey.can_express_interest', false)
            ->assertJsonPath('membership_journey.enrollment.stage', 'Orientation')
            ->assertJsonPath('membership_journey.enrollment.milestones', ['Attend Orientation Class']);

        $this->postJson('/api/v1/my-membership/willingness', ['willing' => true])
            ->assertConflict();

        // Refer & decline -> guest sees neutral declined state without private reason and can express interest again
        $this->actingAs($this->staff, 'sanctum')
            ->postJson("/api/v1/membership-enrollments/{$enrollmentId}/referral", [
                'expected_stage_id' => $stageId,
                'reason' => 'Ready for review',
            ])->assertOk();

        $this->actingAs($this->guest, 'sanctum')
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('membership_journey.enrollment.stage', 'Awaiting final confirmation');

        $this->actingAs($this->reviewer, 'sanctum')
            ->postJson("/api/v1/membership-enrollments/{$enrollmentId}/decision", [
                'decision' => 'declined',
                'expected_stage_id' => $stageId,
                'reason' => 'Confidential pastoral reason',
            ])->assertOk();

        $dashboard = $this->actingAs($this->guest, 'sanctum')
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('membership_journey.enrollment', null)
            ->assertJsonPath('membership_journey.last_decision', 'declined')
            ->assertJsonPath('membership_journey.can_express_interest', true);
        $this->assertStringNotContainsString('Confidential pastoral reason', $dashboard->getContent());
    }

    public function test_active_member_cannot_submit_guest_willingness(): void
    {
        $member = User::factory()->create()->assignRole('Member');
        $active = MemberStatus::query()->firstOrCreate(
            ['church_id' => $member->church_id, 'code' => 'active'],
            ['name' => 'Active']
        );
        $profile = MemberProfile::query()->create([
            'user_id' => $member->id,
            'first_name' => 'Already',
            'last_name' => 'Member',
            'email' => $member->email,
        ]);
        $profile->member_status_id = $active->id;
        $profile->save();

        $this->actingAs($member, 'sanctum')
            ->postJson('/api/v1/my-membership/willingness', ['willing' => true])
            ->assertConflict();
    }
}
