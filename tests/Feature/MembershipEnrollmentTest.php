<?php

namespace Tests\Feature;

use App\Models\Church;
use App\Models\MembershipProcessEnrollment;
use App\Models\User;
use App\Models\VisitorProfile;
use App\Support\MembershipEnrollmentAccess as Access;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Database\QueryException;
use Tests\Support\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MembershipEnrollmentTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private User $account;
    private VisitorProfile $visitor;
    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->staff = User::factory()->create()->givePermissionTo(array_keys(Access::LABELS));
        $this->account = User::factory()->create()->assignRole('Guest');
        $this->visitor = VisitorProfile::recordRegistration($this->account, now());
        $this->url = '/api/v1/visitors/'.$this->visitor->id;
        $this->actingAs($this->staff, 'sanctum');
    }

    private function workflow(): array
    {
        $church = ['church_id' => $this->staff->church_id];
        $revision = DB::table('membership_workflow_revisions')->insertGetId($church + [
            'label' => 'Fictional policy', 'active' => true, 'approved_at' => now(), 'approved_by' => $this->staff->id,
            'allows_pause' => true, 'allows_withdrawal' => true,
        ]);
        $first = DB::table('membership_process_stages')->insertGetId($church + [
            'revision_id' => $revision, 'label' => 'First fixture stage', 'code' => 'first', 'position' => 10,
        ]);
        $last = DB::table('membership_process_stages')->insertGetId($church + [
            'revision_id' => $revision, 'label' => 'Final fixture stage', 'code' => 'last', 'position' => 20, 'allows_referral' => true,
        ]);
        $requirement = DB::table('membership_stage_requirements')->insertGetId($church + [
            'stage_id' => $first, 'code' => 'requirement', 'label' => 'Fictional requirement',
        ]);
        config(['membership-enrollment.enabled' => true]);

        return [$first, $last, $requirement];
    }

    private function willingness(bool $willing = true): int
    {
        return $this->postJson($this->url.'/willingness', [
            'confirmed_at' => now()->subMinute()->format('Y-m-d\TH:i:sP'), 'willing' => $willing,
        ])->assertCreated()->json('data.id');
    }

    public function test_classification_is_independent_and_contact_search_requires_permission(): void
    {
        $this->patchJson($this->url.'/classification', ['classification' => 'visiting_guest', 'reason' => 'Private note'])
            ->assertOk()->assertJsonPath('data.classification', 'visiting_guest');
        $this->getJson('/api/v1/visitors?classification=visiting_guest')->assertOk()->assertJsonPath('meta.total', 1);
        $this->patchJson($this->url.'/classification', ['classification' => 'newcomer'])
            ->assertOk()->assertJsonPath('data.classification', 'newcomer');
        $this->assertSame(['Guest'], $this->account->fresh()->getRoleNames()->all());
        $this->assertDatabaseCount('members', 0);
        $this->assertDatabaseCount('membership_process_history', 2);
        $audit = DB::table('audit_logs')->where('action', 'membership_workflow.classification_changed')->first();
        $this->assertStringNotContainsString('Private note', $audit->changes);
        $this->getJson('/api/v1/visitors?q='.rawurlencode($this->account->email))->assertOk()->assertJsonPath('meta.total', 1);

        $reader = User::factory()->create()->givePermissionTo(Access::VISITORS);
        $this->actingAs($reader, 'sanctum')->getJson($this->url)->assertOk()->assertJsonMissingPath('data.email');
        $this->getJson('/api/v1/visitors?q='.rawurlencode($this->account->email))->assertOk()->assertJsonPath('meta.total', 0);
        $this->patchJson($this->url.'/classification', ['classification' => 'undetermined'])->assertForbidden();
    }

    public function test_member_dashboard_shows_only_currently_verified_milestones(): void
    {
        [, , $requirement] = $this->workflow();
        $id = $this->postJson($this->url.'/enrollments', ['willingness_event_id' => $this->willingness()])
            ->assertCreated()->json('data.id');
        $this->account->syncRoles(['Member']);
        foreach (['verified', 'not_met'] as $result) {
            $this->actingAs($this->staff, 'sanctum')
                ->postJson("/api/v1/membership-enrollments/$id/verifications", ['requirement_id' => $requirement, 'result' => $result])
                ->assertCreated();
            $this->actingAs($this->account, 'sanctum')->getJson('/api/v1/dashboard')->assertOk()
                ->assertJsonPath('name', $this->account->name)
                ->assertJsonPath('milestones', $result === 'verified' ? ['Fictional requirement'] : []);
        }
    }

    public function test_enrollment_requires_approved_workflow_and_current_willingness(): void
    {
        $first = $this->willingness();
        $this->postJson($this->url.'/enrollments', ['willingness_event_id' => $first])->assertConflict()
            ->assertJsonPath('message', 'No approved membership workflow is active.');
        $this->workflow();
        $declined = $this->willingness(false);
        $this->postJson($this->url.'/enrollments', ['willingness_event_id' => $first])->assertConflict();
        $this->postJson($this->url.'/enrollments', ['willingness_event_id' => $declined])->assertConflict();
        $this->assertDatabaseCount('membership_process_enrollments', 0);
    }

    public function test_enrolled_visiting_guest_advances_only_with_verification_and_retains_history(): void
    {
        [$first, $last, $item] = $this->workflow();
        $this->patchJson($this->url.'/classification', ['classification' => 'visiting_guest'])->assertOk();
        $consent = $this->willingness();
        $readOnly = User::factory()->create()->givePermissionTo(Access::VIEW);
        $this->postJson($this->url.'/enrollments', ['willingness_event_id' => $consent, 'assigned_to' => $readOnly->id])
            ->assertUnprocessable()->assertJsonValidationErrors('assigned_to');
        $this->assertDatabaseCount('membership_process_enrollments', 0);
        $profile = $this->account->memberProfile()->create(['first_name' => 'Visitor', 'last_name' => 'Fixture']);
        $original = $profile->fresh()->getAttributes();
        VisitorProfile::recordRegistration(User::factory()->create(), now());
        $id = $this->postJson($this->url.'/enrollments', ['willingness_event_id' => $consent, 'assigned_to' => $this->staff->id])
            ->assertCreated()->assertJsonPath('data.current_stage_id', $first)->json('data.id');
        $this->postJson($this->url.'/enrollments', ['willingness_event_id' => $consent])->assertConflict();
        $this->getJson('/api/v1/membership-process/board')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.visitor.id', $this->visitor->id);
        $path = "/api/v1/membership-enrollments/$id";
        $advance = ['action' => 'advance', 'expected_stage_id' => $first, 'next_stage_id' => $last];
        $this->getJson($path)->assertOk()->assertJsonPath('data.available_actions.verify', true)
            ->assertJsonMissingPath('data.available_actions.advance');
        $this->postJson($path.'/transitions', $advance)->assertConflict();
        $this->postJson($path.'/verifications', ['requirement_id' => $item, 'result' => 'verified'])->assertCreated();
        $this->getJson($path)->assertOk()->assertJsonPath('data.available_actions.advance.next_stage_id', $last);
        $this->postJson($path.'/verifications', ['requirement_id' => $item, 'result' => 'not_met'])->assertCreated();
        $this->postJson($path.'/transitions', $advance)->assertConflict();
        $this->postJson($path.'/verifications', ['requirement_id' => $item, 'result' => 'verified'])->assertCreated();
        $this->postJson($path.'/transitions', ['action' => 'pause', 'expected_stage_id' => $first])->assertOk();
        $this->postJson($path.'/transitions', $advance)->assertConflict();
        $this->postJson($path.'/transitions', ['action' => 'resume', 'expected_stage_id' => $first])->assertOk();
        $this->postJson($path.'/transitions', $advance)->assertOk()->assertJsonPath('data.current_stage_id', $last);
        $this->postJson($path.'/transitions', $advance)->assertConflict();
        $this->postJson($path.'/referral', ['expected_stage_id' => $last, 'reason' => 'Fictional referral'])->assertOk()
            ->assertJsonPath('data.status', 'referred_for_review');
        $this->getJson('/api/v1/membership-enrollments/review-queue')->assertOk()
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.applicant_name', $this->account->name)
            ->assertJsonPath('data.0.referred_at', fn ($value) => is_string($value));
        $reviewer = User::factory()->create()->assignRole('Admin');
        $this->actingAs($reviewer, 'sanctum')->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('reviews', 1)
            ->assertJsonPath('approved_this_month', 0)
            ->assertJsonPath('total_members', 1)
            ->assertJsonPath('total_guests', 2);
        $this->actingAs($this->staff, 'sanctum');
        $this->postJson($this->url.'/enrollments', ['willingness_event_id' => $consent])->assertConflict();
        $this->postJson($path.'/transitions', ['action' => 'withdraw', 'expected_stage_id' => $last, 'reason' => 'Fictional withdrawal'])
            ->assertOk()->assertJsonPath('data.status', 'withdrawn');
        $this->actingAs($reviewer, 'sanctum')->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('reviews', 0);
        $this->actingAs($this->staff, 'sanctum');
        $this->getJson('/api/v1/membership-process/board')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($path.'/history')->assertOk()->assertJsonPath('meta.total', 9);
        $this->assertEquals($original, $profile->fresh()->getAttributes());
        $this->assertSame(['Guest'], $this->account->fresh()->getRoleNames()->all());
        $this->assertTrue($this->account->fresh()->is_active);
    }

    public function test_permissions_and_church_boundaries(): void
    {
        $this->workflow();
        $consent = $this->willingness();
        $id = $this->postJson($this->url.'/enrollments', ['willingness_event_id' => $consent])->assertCreated()->json('data.id');
        $reader = User::factory()->create()->givePermissionTo(Access::VIEW);
        $this->actingAs($reader, 'sanctum')->getJson('/api/v1/auth/me')
            ->assertOk()->assertJsonFragment([Access::VIEW]);
        $this->postJson("/api/v1/membership-enrollments/$id/transitions", [])->assertForbidden();
        $otherChurch = Church::query()->create(['name' => 'Other Fixture', 'slug' => 'other-membership-fixture']);
        $outsider = User::factory()->create(['church_id' => $otherChurch->id])->givePermissionTo(array_keys(Access::LABELS));
        $this->actingAs($outsider, 'sanctum')->getJson($this->url)->assertNotFound();
        $this->getJson("/api/v1/membership-enrollments/$id")->assertNotFound();

        $admin = User::factory()->create()->assignRole('Admin');
        $catalog = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/access')->assertOk()->json('permissions');
        foreach (array_keys(Access::LABELS) as $permission) {
            $this->assertContains($permission, array_column($catalog, 'route'));
            $this->assertTrue($admin->can($permission));
        }
    }

    public function test_database_rejects_duplicate_open_enrollment(): void
    {
        $this->workflow();
        $consent = $this->willingness();
        $id = $this->postJson($this->url.'/enrollments', ['willingness_event_id' => $consent])->assertCreated()->json('data.id');
        $this->expectException(UniqueConstraintViolationException::class);
        MembershipProcessEnrollment::query()->findOrFail($id)->replicate(['open_visitor_id'])->save();
    }

    public function test_open_enrollment_blocks_archive_and_assignment_is_append_only(): void
    {
        [$stage] = $this->workflow();
        $this->staff->givePermissionTo(Access::ASSIGN, Access::VISITOR_ARCHIVE, Access::VISITOR_RESTORE);
        $consent = $this->willingness();
        $enrollment = $this->postJson($this->url.'/enrollments', ['willingness_event_id' => $consent])
            ->assertCreated()->json('data.id');
        $path = "/api/v1/membership-enrollments/$enrollment";
        $this->patchJson($this->url.'/archive', ['reason' => 'Fixture archive attempt'])->assertConflict();
        $this->postJson($path.'/transitions', ['action' => 'pause', 'expected_stage_id' => $stage])->assertOk();
        $this->patchJson($this->url.'/archive', ['reason' => 'Fixture archive attempt'])->assertConflict();
        $worker = User::factory()->create()->givePermissionTo(Access::VIEW, Access::PROGRESS);
        $otherChurch = Church::query()->create(['name' => 'Other Church', 'slug' => 'other-assignment-fixture']);
        $outsider = User::factory()->create(['church_id' => $otherChurch->id])->givePermissionTo(Access::VIEW, Access::PROGRESS);
        $this->patchJson($path.'/assignment', ['assigned_to' => $outsider->id, 'reason' => 'Wrong church'])
            ->assertUnprocessable()->assertJsonValidationErrors('assigned_to');
        $this->actingAs($worker, 'sanctum')->patchJson($path.'/assignment', ['assigned_to' => null, 'reason' => 'Forbidden'])
            ->assertForbidden();
        $this->actingAs($this->staff, 'sanctum')->patchJson($path.'/assignment', [
            'assigned_to' => $worker->id, 'reason' => 'Fictional private assignment note',
        ])->assertOk()->assertJsonPath('data.assigned_to', $worker->id);
        $this->patchJson($path.'/assignment', ['assigned_to' => null, 'reason' => 'Unassigned'])->assertOk()
            ->assertJsonPath('data.assigned_to', null);
        $this->assertSame(2, DB::table('membership_process_history')->where('enrollment_id', $enrollment)
            ->where('event', 'assignment_changed')->count());
        $this->assertStringNotContainsString('Fictional private assignment note',
            DB::table('audit_logs')->where('action', 'membership_workflow.assignment_changed')->value('changes'));
        $this->postJson($path.'/transitions', ['action' => 'withdraw', 'expected_stage_id' => $stage, 'reason' => 'Fixture withdrawal'])->assertOk();
        $this->patchJson($path.'/assignment', ['assigned_to' => $worker->id, 'reason' => 'Closed'])->assertConflict();
        $this->patchJson($this->url.'/archive', ['reason' => 'Closed enrollment'])->assertOk();
        $this->patchJson($this->url.'/restore', ['reason' => 'Restore fixture'])->assertOk();
        $this->assertDatabaseHas('membership_process_enrollments', ['id' => $enrollment, 'status' => 'withdrawn']);
    }

    public function test_database_rejects_a_stage_outside_the_enrollment_revision(): void
    {
        $this->workflow();
        $consent = $this->willingness();
        $id = $this->postJson($this->url.'/enrollments', ['willingness_event_id' => $consent])->assertCreated()->json('data.id');
        $church = ['church_id' => $this->staff->church_id];
        $revision = DB::table('membership_workflow_revisions')->insertGetId($church + ['label' => 'Other fictional revision']);
        $stage = DB::table('membership_process_stages')->insertGetId($church + [
            'revision_id' => $revision, 'label' => 'Other stage', 'code' => 'other', 'position' => 10,
        ]);

        $this->expectException(QueryException::class);
        DB::table('membership_process_enrollments')->where('id', $id)->update(['current_stage_id' => $stage]);
    }

    public function test_backfill_is_preview_only_by_default_and_idempotent_when_requested(): void
    {
        $known = User::factory()->create()->assignRole('Guest');
        $unknown = User::factory()->create()->assignRole('Guest');
        \App\Services\AuthenticationAudit::record('account.created', $known, null, 'guest_registration');
        $this->artisan('visitors:backfill')->expectsOutput('Visitor records to create as undetermined: 1')->assertSuccessful();
        $this->assertDatabaseMissing('visitor_profiles', ['user_id' => $known->id]);
        $this->artisan('visitors:backfill', ['--apply' => true])->assertSuccessful();
        $this->artisan('visitors:backfill', ['--apply' => true])->expectsOutput('Created 0 visitor records.')->assertSuccessful();
        $this->assertDatabaseHas('visitor_profiles', ['user_id' => $known->id, 'classification' => 'undetermined']);
        $this->assertDatabaseMissing('visitor_profiles', ['user_id' => $unknown->id]);
    }
}
