<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Church;
use App\Models\MemberFollowUp;
use App\Models\MemberProfile;
use App\Models\MemberStatus;
use App\Models\User;
use App\Support\CurrentChurch;
use App\Support\FollowUpAccess as Access;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class MemberFollowUpTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $account;
    private MemberProfile $member;
    private int $statusId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-04-30 16:00:00', 'UTC'));
        config(['member-follow-ups.recognized_active_statuses' => ['recognized_active']]);
        $this->manager = User::factory()->create();
        $this->manager->givePermissionTo(Access::VIEW_STATUS, Access::VIEW_DETAILS, Access::MANAGE_ALL, Access::MANAGE_COVERAGE);
        $this->manager->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('members.view', 'web'));
        $this->account = User::factory()->create();
        $this->statusId = MemberStatus::query()->create([
            'code' => 'recognized_active', 'name' => 'Recognized Active',
        ])->id;
        $this->member = $this->account->memberProfile()->create(['first_name' => 'Test', 'last_name' => 'Member']);
        $this->member->forceFill(['member_status_id' => $this->statusId, 'date_joined' => '2026-01-01 00:00:00'])->save();
        $this->actingAs($this->manager, 'sanctum');
    }

    private function memberUrl(): string
    {
        return "/api/v1/members/records/{$this->member->id}";
    }

    private function recordAttendance(string $time, ?string $entered = null, bool $withinSession = true): void
    {
        $attendedAt = CarbonImmutable::parse($time, 'UTC');
        $session = AttendanceSession::query()->create([
            'title' => 'Service', 'status' => 'closed', 'started_by' => $this->manager->id,
            'started_at' => $withinSession ? $attendedAt->subHour() : $attendedAt->addHour(),
            'ended_at' => $attendedAt->addHours(2),
        ]);
        $attempt = $session->records()->create([
            'member_id' => $this->member->id, 'checked_in_by' => $this->manager->id,
            'check_in_method' => 'manual', 'checked_in_at' => $attendedAt,
        ]);
        if ($entered) {
            $attempt->forceFill(['created_at' => $entered])->save();
        }
    }

    private function certify(string $start = '2027-01-01', string $end = '2027-05-01'): void
    {
        $this->postJson('/api/v1/attendance/monitoring-periods', [
            'starts_on' => $start, 'ends_before' => $end, 'reason' => 'Verified continuous data collection.',
        ])->assertCreated();
    }

    public function test_cutoff_uses_completed_manila_months_and_directory_filters_before_pagination(): void
    {
        $this->recordAttendance('2027-01-15 05:00:00');
        $this->certify();
        $this->travel(-1)->seconds();
        $this->getJson($this->memberUrl().'/attendance-summary')->assertOk()
            ->assertJsonPath('data.attendance_status', 'recently_attended');

        $this->travel(1)->seconds();
        $this->getJson($this->memberUrl().'/attendance-summary')->assertOk()
            ->assertJsonPath('data.window_starts_on', '2027-02-01')
            ->assertJsonPath('data.window_ends_before', '2027-05-01')
            ->assertJsonPath('data.attendance_status', 'follow_up_due')
            ->assertJsonPath('data.may_start_follow_up', true);

        foreach (range(1, 16) as $number) {
            MemberProfile::query()->create(['first_name' => 'Unclassified', 'last_name' => (string) $number]);
        }
        $this->getJson('/api/v1/members/records?attendance_status=follow_up_due')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $this->member->id)
            ->assertJsonPath('data.0.membership_status.code', 'recognized_active');
        $this->getJson('/api/v1/members/records?attendance_status=follow_up_due&q=test+member')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $this->member->id);
        $this->getJson('/api/v1/members/records?attendance_status=follow_up_due&q=unclassified')
            ->assertOk()->assertJsonPath('meta.total', 0);
        $this->assertDatabaseCount('member_follow_ups', 0);
    }

    public function test_absence_requires_coverage_verified_attendance_and_approved_membership(): void
    {
        $url = $this->memberUrl().'/attendance-summary';
        $this->getJson($url)->assertOk()->assertJsonPath('data.attendance_status', 'insufficient_attendance_data')
            ->assertJsonPath('data.last_verified_attendance_at', null);
        $this->recordAttendance('2027-01-15 05:00:00');
        $this->certify('2027-03-01');
        $this->getJson($url)->assertOk()->assertJsonPath('data.eligibility_reason', 'missing_certified_coverage');
        $this->certify();
        $this->member->forceFill(['date_joined' => '2027-03-01 00:00:00'])->save();
        $this->getJson($url)->assertOk()->assertJsonPath('data.attendance_status', 'insufficient_attendance_data');
        config(['member-follow-ups.recognized_active_statuses' => []]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.attendance_status', 'not_monitored');
    }

    public function test_retroactive_attendance_uses_check_in_time_and_ignores_invalid_timestamps(): void
    {
        $this->certify();
        $this->recordAttendance('2027-01-15 05:00:00');
        $this->recordAttendance('2027-04-10 05:00:00', withinSession: false);
        $this->recordAttendance('2027-05-02 05:00:00');
        $this->getJson($this->memberUrl().'/attendance-summary')->assertOk()
            ->assertJsonPath('data.attendance_status', 'follow_up_due');

        $this->recordAttendance('2027-03-15 05:00:00', '2027-04-30 16:00:00');
        $this->getJson($this->memberUrl().'/attendance-summary')->assertOk()
            ->assertJsonPath('data.last_verified_attendance_at', '2027-03-15T05:00:00.000000Z')
            ->assertJsonPath('data.attendance_status', 'recently_attended');
        $this->postJson($this->memberUrl().'/follow-ups')->assertConflict();
    }

    public function test_coverage_can_span_multiple_certifications_but_cannot_have_gaps(): void
    {
        $this->recordAttendance('2027-01-15 05:00:00');
        $this->certify('2027-02-01', '2027-03-01');
        $this->certify('2027-03-02', '2027-05-01');
        $this->getJson($this->memberUrl().'/attendance-summary')->assertOk()
            ->assertJsonPath('data.attendance_status', 'insufficient_attendance_data');

        $this->certify('2027-03-01', '2027-03-02');
        $this->getJson($this->memberUrl().'/attendance-summary')->assertOk()
            ->assertJsonPath('data.attendance_status', 'follow_up_due');

        config(['member-follow-ups.threshold_months' => 4]);
        $this->getJson($this->memberUrl().'/attendance-summary')->assertOk()
            ->assertJsonPath('data.threshold_months', 4)
            ->assertJsonPath('data.attendance_status', 'recently_attended');
    }

    public function test_exemption_expires_on_the_manila_review_date(): void
    {
        $this->certify();
        $this->recordAttendance('2027-01-15 05:00:00');
        $this->postJson($this->memberUrl().'/follow-up-deferrals', [
            'kind' => 'exemption', 'reason' => 'Approved arrangement.', 'review_on' => '2027-05-02',
        ])->assertCreated()->assertJsonPath('data.recorded_by', $this->manager->id);
        $this->getJson($this->memberUrl().'/attendance-summary')->assertOk()
            ->assertJsonPath('data.deferred_until', '2027-05-02')->assertJsonPath('data.may_start_follow_up', false);
        $this->postJson($this->memberUrl().'/follow-ups')->assertConflict();
        $this->travel(1)->day();
        $this->getJson($this->memberUrl().'/attendance-summary')->assertOk()
            ->assertJsonPath('data.deferred_until', null)->assertJsonPath('data.may_start_follow_up', true);
    }

    public function test_case_workflow_preserves_attempts_membership_and_account_and_prevents_reopening_episode(): void
    {
        $this->certify();
        $this->recordAttendance('2027-01-15 05:00:00');
        $worker = User::factory()->create()->givePermissionTo(Access::VIEW_DETAILS, Access::MANAGE_ASSIGNED);
        $workerId = $worker->id;
        $token = $this->account->createToken('test-session');
        $id = $this->postJson($this->memberUrl().'/follow-ups')
            ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->postJson($this->memberUrl().'/follow-ups')->assertConflict();

        $url = "/api/v1/member-follow-ups/{$id}";
        $this->patchJson($url.'/assignment', [
            'assigned_to' => $workerId, 'due_at' => '2027-05-02T10:00:00+08:00',
        ])->assertOk()->assertJsonPath('data.assigned_to', $workerId)
            ->assertJsonPath('data.due_at', '2027-05-02T02:00:00.000000Z');

        $this->actingAs($worker, 'sanctum');
        $this->getJson('/api/v1/member-follow-ups?queue=first_contact')->assertOk()
            ->assertJsonPath('data.0.member.id', $this->member->id);
        $this->patchJson($url.'/assignment', ['assigned_to' => null])->assertForbidden();
        $this->patchJson($url.'/status', ['status' => 'contacted'])->assertConflict();
        $this->postJson($url.'/attempts', [
            'contact_method' => 'phone', 'attempted_at' => '2027-05-01T00:00:00+08:00',
            'outcome' => 'contacted', 'notes' => 'Private test note.',
        ])->assertCreated();
        $this->patchJson($url.'/status', ['status' => 'contacted'])->assertOk();
        $this->getJson('/api/v1/member-follow-ups?queue=first_contact')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/member-follow-ups?queue=open')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->postJson($url.'/refer', ['reason' => 'Authorized review requested.'])->assertOk();
        $this->postJson($url.'/resolve', ['outcome' => 'referred_for_membership_review'])->assertOk()
            ->assertJsonPath('data.status', 'resolved');
        $this->getJson($url.'/attempts')->assertOk()->assertJsonPath('data.0.notes', 'Private test note.');
        $this->postJson($url.'/attempts')->assertConflict();

        $reviewer = User::factory()->create()->givePermissionTo(Access::REVIEW);
        $this->actingAs($reviewer, 'sanctum');
        $this->getJson($url)->assertOk();
        $this->getJson($url.'/attempts')->assertForbidden();
        $this->postJson($url.'/resolve', ['outcome' => 'membership_retained'])->assertForbidden();

        $this->actingAs($this->manager, 'sanctum');
        $this->postJson($this->memberUrl().'/follow-ups')->assertConflict();
        $this->assertSame($this->statusId, (int) $this->member->fresh()->member_status_id);
        $this->assertNull($this->member->fresh()->archived_at);
        $this->assertTrue($this->account->fresh()->is_active);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->accessToken->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'member_follow_up.resolved']);
        $audit = \Illuminate\Support\Facades\DB::table('audit_logs')->where('action', 'member_follow_up.attempt_recorded')->value('changes');
        $this->assertStringNotContainsString('Private test note.', $audit);
    }

    public function test_permissions_and_cross_church_access_are_enforced(): void
    {
        $this->certify();
        $this->recordAttendance('2027-01-15 05:00:00');
        $id = $this->postJson($this->memberUrl().'/follow-ups')->assertCreated()->json('data.id');
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonFragment([Access::MANAGE_ALL]);

        $viewer = User::factory()->create()->givePermissionTo(Access::VIEW_STATUS, 'members.view');
        $this->actingAs($viewer, 'sanctum');
        $this->getJson($this->memberUrl().'/attendance-summary')->assertOk();
        $this->postJson($this->memberUrl().'/follow-ups')->assertForbidden();
        $this->getJson("/api/v1/member-follow-ups/{$id}")->assertForbidden();

        $church = Church::query()->create(['name' => 'Other Church', 'slug' => 'other-church']);
        $outsider = User::factory()->create(['church_id' => $church->id])->givePermissionTo(Access::VIEW_DETAILS, Access::MANAGE_ALL);
        $this->actingAs($outsider, 'sanctum');
        $this->getJson("/api/v1/member-follow-ups/{$id}")->assertNotFound();

        config(['church.default_slug' => $church->slug]);
        $foreign = MemberProfile::query()->create(['first_name' => 'Foreign', 'last_name' => 'Member']);
        config(['church.default_slug' => Church::query()->findOrFail($this->manager->church_id)->slug]);
        $this->actingAs($this->manager, 'sanctum');
        $this->getJson("/api/v1/members/records/{$foreign->id}/attendance-summary")->assertNotFound();
        $this->patchJson("/api/v1/member-follow-ups/{$id}/assignment", ['assigned_to' => $outsider->id])
            ->assertUnprocessable()->assertJsonValidationErrors('assigned_to');
        $this->assertNotSame($church->id, app(CurrentChurch::class)->id());
    }

    public function test_database_rejects_a_second_open_case(): void
    {
        $this->certify();
        $this->recordAttendance('2027-01-15 05:00:00');
        $id = $this->postJson($this->memberUrl().'/follow-ups')->assertCreated()->json('data.id');
        $duplicate = MemberFollowUp::query()->findOrFail($id)->replicate(['open_member_id']);
        $duplicate->last_attended_at = '2027-01-16 05:00:00';

        $this->expectException(UniqueConstraintViolationException::class);
        $duplicate->save();
    }
}
