<?php

namespace Tests\Feature;

use App\Models\AttendanceIdentity;
use App\Models\MemberProfile;
use App\Models\MembershipProcessEnrollment;
use App\Models\User;
use App\Models\VisitorProfile;
use App\Services\AttendanceIdentityService;
use App\Support\MembershipEnrollmentAccess as Access;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class MembershipFinalDecisionTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private User $reviewer;
    private User $account;
    private VisitorProfile $visitor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->staff = User::factory()->create()->givePermissionTo(array_keys(Access::LABELS));
        $this->reviewer = User::factory()->create()->givePermissionTo([Access::REVIEW, Access::DECIDE]);
        $this->account = User::factory()->create(['name' => 'Elena Marie Cruz'])->assignRole('Guest');
        $this->visitor = VisitorProfile::recordRegistration($this->account, now());
    }

    private function createReferredEnrollment(?VisitorProfile $visitor = null): array
    {
        $visitor ??= $this->visitor;
        $church = ['church_id' => $this->staff->church_id];
        $revision = DB::table('membership_workflow_revisions')->insertGetId($church + [
            'label' => 'Review Policy',
            'active' => true,
            'approved_at' => now(),
            'approved_by' => $this->staff->id,
            'allows_pause' => true,
            'allows_withdrawal' => true,
        ]);
        $stage = DB::table('membership_process_stages')->insertGetId($church + [
            'revision_id' => $revision,
            'label' => 'Final Review Stage',
            'code' => 'final_review',
            'position' => 10,
            'allows_referral' => true,
        ]);
        config(['membership-enrollment.enabled' => true]);

        $this->actingAs($this->staff, 'sanctum');
        $willingnessId = $this->postJson("/api/v1/visitors/{$visitor->id}/willingness", [
            'confirmed_at' => now()->subMinute()->format('Y-m-d\TH:i:sP'),
            'willing' => true,
        ])->assertCreated()->json('data.id');

        $enrollmentId = $this->postJson("/api/v1/visitors/{$visitor->id}/enrollments", [
            'willingness_event_id' => $willingnessId,
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/membership-enrollments/{$enrollmentId}/referral", [
            'expected_stage_id' => $stage,
            'reason' => 'Ready for leadership review',
        ])->assertOk();

        return [$enrollmentId, $stage];
    }

    public function test_approving_guest_visitor_creates_member_promotes_role_links_attendance_and_updates_dashboard(): void
    {
        $customRole = Role::findOrCreate("church:{$this->account->church_id}:choir", 'web');
        $this->account->assignRole($customRole);

        $visitorIdentity = app(AttendanceIdentityService::class)->forVisitor($this->visitor);
        $this->assertNull($visitorIdentity->member_id);

        [$enrollmentId, $stageId] = $this->createReferredEnrollment();

        $this->actingAs($this->reviewer, 'sanctum');

        $this->getJson("/api/v1/membership-enrollments/{$enrollmentId}")
            ->assertOk()
            ->assertJsonPath('data.available_actions.decide', true)
            ->assertJsonPath('data.final_decision', null)
            ->assertJsonPath('data.applicant_profile.exists', false)
            ->assertJsonPath('data.applicant_profile.suggested_first_name', 'Elena')
            ->assertJsonPath('data.applicant_profile.suggested_last_name', 'Marie Cruz');

        $adminReviewer = User::factory()->create()->assignRole('Admin')->givePermissionTo(Access::REVIEW);
        $this->actingAs($adminReviewer, 'sanctum')
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('reviews', 1)
            ->assertJsonPath('approved_this_month', 0);

        $this->actingAs($this->reviewer, 'sanctum');
        $this->postJson("/api/v1/membership-enrollments/{$enrollmentId}/decision", [
            'decision' => 'approved',
            'expected_stage_id' => $stageId,
            'first_name' => 'Elena',
            'last_name' => 'Cruz',
            'reason' => 'Private approval note',
        ])
            ->assertOk()
            ->assertJsonPath('data.final_decision.decision', 'approved')
            ->assertJsonPath('data.final_decision.decided_by', $this->reviewer->id);

        $profile = MemberProfile::query()->where('user_id', $this->account->id)->first();
        $this->assertNotNull($profile);
        $this->assertSame('Elena', $profile->first_name);
        $this->assertSame('Cruz', $profile->last_name);
        $this->assertSame('active', $profile->membershipStatus?->code);
        $this->assertNotNull($profile->date_joined);

        $roles = $this->account->fresh()->getRoleNames()->all();
        $this->assertNotContains('Guest', $roles);
        $this->assertContains('Member', $roles);
        $this->assertContains($customRole->name, $roles);

        $linkedIdentity = AttendanceIdentity::query()->find($visitorIdentity->id);
        $this->assertSame($profile->id, $linkedIdentity->member_id);
        $this->assertSame($this->visitor->id, $linkedIdentity->visitor_profile_id);

        $this->actingAs($this->account->fresh(), 'sanctum')
            ->getJson('/api/v1/attendance/my-id')
            ->assertOk()
            ->assertJsonPath('data.attendance_reference', $visitorIdentity->public_reference);

        $this->assertDatabaseHas('membership_final_decisions', [
            'enrollment_id' => $enrollmentId,
            'decision' => 'approved',
            'decided_by' => $this->reviewer->id,
        ]);

        $enrollment = MembershipProcessEnrollment::query()->findOrFail($enrollmentId);
        $this->assertSame('referred_for_review', $enrollment->status);
        $this->assertNotNull($enrollment->closed_at);

        $auditLogs = DB::table('audit_logs')->whereIn('action', ['member.approved', 'membership_workflow.approved'])->get();
        $this->assertCount(2, $auditLogs);
        foreach ($auditLogs as $log) {
            $this->assertStringNotContainsString('Private approval note', $log->changes);
        }

        $this->actingAs($adminReviewer, 'sanctum')
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('reviews', 0)
            ->assertJsonPath('approved_this_month', 1);

        $this->actingAs($this->reviewer, 'sanctum');
        $this->getJson('/api/v1/membership-enrollments/review-queue')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->actingAs($this->staff, 'sanctum');
        $newWillingness = $this->postJson("/api/v1/visitors/{$this->visitor->id}/willingness", [
            'confirmed_at' => now()->format('Y-m-d\TH:i:sP'),
            'willing' => true,
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/visitors/{$this->visitor->id}/enrollments", [
            'willingness_event_id' => $newWillingness,
        ])->assertConflict()->assertJsonPath('message', 'Visitor cannot be enrolled: profile_ineligible.');
    }

    public function test_approving_visitor_with_existing_unclassified_profile_promotes_in_place_without_names(): void
    {
        $existingProfile = MemberProfile::query()->create([
            'user_id' => $this->account->id,
            'first_name' => 'Existing',
            'last_name' => 'Profile',
            'email' => $this->account->email,
        ]);
        $this->assertSame('unclassified', $existingProfile->membershipStatus?->code);

        [$enrollmentId, $stageId] = $this->createReferredEnrollment();

        $this->actingAs($this->reviewer, 'sanctum');

        $this->getJson("/api/v1/membership-enrollments/{$enrollmentId}")
            ->assertOk()
            ->assertJsonPath('data.applicant_profile.exists', true)
            ->assertJsonPath('data.applicant_profile.suggested_first_name', 'Existing')
            ->assertJsonPath('data.applicant_profile.suggested_last_name', 'Profile');

        $this->postJson("/api/v1/membership-enrollments/{$enrollmentId}/decision", [
            'decision' => 'approved',
            'expected_stage_id' => $stageId,
        ])->assertOk()->assertJsonPath('data.final_decision.decision', 'approved');

        $this->assertSame(1, MemberProfile::query()->where('user_id', $this->account->id)->count());
        $existingProfile->refresh();
        $this->assertSame('active', $existingProfile->membershipStatus?->code);
        $this->assertNotNull($existingProfile->date_joined);
        $this->assertSame('Existing', $existingProfile->first_name);
        $this->assertSame('Profile', $existingProfile->last_name);
    }

    public function test_approving_without_existing_profile_requires_first_and_last_name(): void
    {
        [$enrollmentId, $stageId] = $this->createReferredEnrollment();

        $this->actingAs($this->reviewer, 'sanctum')
            ->postJson("/api/v1/membership-enrollments/{$enrollmentId}/decision", [
                'decision' => 'approved',
                'expected_stage_id' => $stageId,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['first_name', 'last_name']);
    }

    public function test_declining_requires_reason_closes_without_member_promotion_and_allows_reenrollment(): void
    {
        [$enrollmentId, $stageId] = $this->createReferredEnrollment();

        $this->actingAs($this->reviewer, 'sanctum');

        $this->postJson("/api/v1/membership-enrollments/{$enrollmentId}/decision", [
            'decision' => 'declined',
            'expected_stage_id' => $stageId,
        ])->assertUnprocessable()->assertJsonValidationErrors(['reason']);

        $this->postJson("/api/v1/membership-enrollments/{$enrollmentId}/decision", [
            'decision' => 'declined',
            'expected_stage_id' => $stageId,
            'reason' => 'Confidential pastoral feedback',
        ])
            ->assertOk()
            ->assertJsonPath('data.final_decision.decision', 'declined');

        $this->assertDatabaseHas('membership_final_decisions', [
            'enrollment_id' => $enrollmentId,
            'decision' => 'declined',
            'decided_by' => $this->reviewer->id,
        ]);
        $this->assertDatabaseCount('members', 0);
        $this->assertSame(['Guest'], $this->account->fresh()->getRoleNames()->all());

        $history = DB::table('membership_process_history')
            ->where('enrollment_id', $enrollmentId)
            ->where('event', 'declined')
            ->first();
        $this->assertSame('Confidential pastoral feedback', $history->note);

        $audit = DB::table('audit_logs')->where('action', 'membership_workflow.declined')->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('Confidential pastoral feedback', $audit->changes);

        $this->actingAs($this->staff, 'sanctum');
        $newWillingness = $this->postJson("/api/v1/visitors/{$this->visitor->id}/willingness", [
            'confirmed_at' => now()->format('Y-m-d\TH:i:sP'),
            'willing' => true,
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/visitors/{$this->visitor->id}/enrollments", [
            'willingness_event_id' => $newWillingness,
        ])->assertCreated();
    }

    public function test_rbac_self_approval_and_state_guardrails(): void
    {
        [$enrollmentId, $stageId] = $this->createReferredEnrollment();

        // REVIEW without DECIDE: forbidden and no available_actions.decide
        $reviewOnly = User::factory()->create()->givePermissionTo(Access::REVIEW);
        $this->actingAs($reviewOnly, 'sanctum');
        $this->getJson("/api/v1/membership-enrollments/{$enrollmentId}")
            ->assertOk()
            ->assertJsonMissingPath('data.available_actions.decide');
        $this->postJson("/api/v1/membership-enrollments/{$enrollmentId}/decision", [
            'decision' => 'declined',
            'expected_stage_id' => $stageId,
            'reason' => 'Not authorized',
        ])->assertForbidden();

        // Self-approval: forbidden even with REVIEW + DECIDE
        $this->account->givePermissionTo([Access::REVIEW, Access::DECIDE]);
        $this->actingAs($this->account, 'sanctum');
        $this->getJson("/api/v1/membership-enrollments/{$enrollmentId}")
            ->assertOk()
            ->assertJsonMissingPath('data.available_actions.decide');
        $this->postJson("/api/v1/membership-enrollments/{$enrollmentId}/decision", [
            'decision' => 'approved',
            'expected_stage_id' => $stageId,
            'first_name' => 'Elena',
            'last_name' => 'Cruz',
        ])->assertForbidden();

        // REVIEW + DECIDE without VIEW: sees decide = true, can decide, and can still GET enrollment afterward
        $this->actingAs($this->reviewer, 'sanctum');
        $this->getJson("/api/v1/membership-enrollments/{$enrollmentId}")
            ->assertOk()
            ->assertJsonPath('data.available_actions.decide', true);

        $this->postJson("/api/v1/membership-enrollments/{$enrollmentId}/decision", [
            'decision' => 'declined',
            'expected_stage_id' => $stageId,
            'reason' => 'Deferred for now',
        ])->assertOk();

        $this->getJson("/api/v1/membership-enrollments/{$enrollmentId}")
            ->assertOk()
            ->assertJsonPath('data.final_decision.decision', 'declined')
            ->assertJsonPath('data.final_decision.decided_by', $this->reviewer->id)
            ->assertJsonPath('data.available_actions', []);

        // Already closed returns 409
        $this->postJson("/api/v1/membership-enrollments/{$enrollmentId}/decision", [
            'decision' => 'approved',
            'expected_stage_id' => $stageId,
            'first_name' => 'Elena',
            'last_name' => 'Cruz',
        ])->assertConflict();

        // Unreferred enrollment returns 409
        $otherAccount = User::factory()->create()->assignRole('Guest');
        $otherVisitor = VisitorProfile::recordRegistration($otherAccount, now());
        $this->actingAs($this->staff, 'sanctum');
        $willingnessId = $this->postJson("/api/v1/visitors/{$otherVisitor->id}/willingness", [
            'confirmed_at' => now()->subMinute()->format('Y-m-d\TH:i:sP'),
            'willing' => true,
        ])->assertCreated()->json('data.id');
        $openEnrollmentId = $this->postJson("/api/v1/visitors/{$otherVisitor->id}/enrollments", [
            'willingness_event_id' => $willingnessId,
        ])->assertCreated()->json('data.id');

        $this->actingAs($this->reviewer, 'sanctum')
            ->postJson("/api/v1/membership-enrollments/{$openEnrollmentId}/decision", [
                'decision' => 'declined',
                'expected_stage_id' => $stageId,
                'reason' => 'Not referred yet',
            ])->assertConflict();
    }
}
