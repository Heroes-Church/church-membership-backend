<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\MemberFollowUp;
use App\Models\MemberProfile;
use App\Models\MemberStatus;
use App\Models\MembershipProcessEnrollment;
use App\Models\Ministry;
use App\Models\MinistryMember;
use App\Models\User;
use App\Models\VisitorProfile;
use App\Services\AttendanceIdentityService;
use App\Support\FollowUpAccess;
use App\Support\MembershipEnrollmentAccess as Access;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class ReportsAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Admin');
    }

    public function test_attendance_report_aggregates_members_visitors_walkins_and_audits_export(): void
    {
        $guestRole = User::factory()->create()->assignRole('Guest');
        $this->actingAs($guestRole, 'sanctum')
            ->getJson('/api/v1/reports/attendance')
            ->assertForbidden();

        $session = AttendanceSession::query()->create([
            'title' => 'Sunday English Service',
            'session_type' => 'sunday_service',
            'congregation' => 'english',
            'status' => 'open',
            'started_at' => now()->subDays(2),
            'started_by' => $this->admin->id,
        ]);

        // 1 member check-in (QR, in_person)
        $memberUser = User::factory()->create()->assignRole('Member');
        $memberProfile = MemberProfile::query()->create([
            'user_id' => $memberUser->id,
            'first_name' => 'John',
            'last_name' => 'Member',
            'email' => $memberUser->email,
        ]);
        $memberIdentity = app(AttendanceIdentityService::class)->forMember($memberProfile);
        AttendanceRecord::query()->create([
            'attendance_session_id' => $session->id,
            'member_id' => $memberProfile->id,
            'attendance_identity_id' => $memberIdentity->id,
            'checked_in_by' => $this->admin->id,
            'check_in_method' => 'qr',
            'attendance_mode' => 'in_person',
            'checked_in_at' => now()->subDays(2),
        ]);

        // 1 linked visitor check-in (self, online)
        $visitor = VisitorProfile::recordRegistration($guestRole, now()->subDays(3));
        $visitorIdentity = app(AttendanceIdentityService::class)->forVisitor($visitor);
        AttendanceRecord::query()->create([
            'attendance_session_id' => $session->id,
            'member_id' => null,
            'attendance_identity_id' => $visitorIdentity->id,
            'checked_in_by' => $guestRole->id,
            'check_in_method' => 'self',
            'attendance_mode' => 'online',
            'checked_in_at' => now()->subDays(2),
        ]);

        // 1 unlinked walk-in guest (public, in_person)
        AttendanceRecord::query()->create([
            'attendance_session_id' => $session->id,
            'member_id' => null,
            'attendance_identity_id' => null,
            'checked_in_by' => null,
            'check_in_method' => 'public',
            'attendance_mode' => 'in_person',
            'guest_first_name' => 'Walkin',
            'guest_last_name' => 'Guest',
            'checked_in_at' => now()->subDays(2),
        ]);

        $from = now('Asia/Manila')->subDays(7)->toDateString();
        $to = now('Asia/Manila')->toDateString();

        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/reports/attendance?from={$from}&to={$to}&export=1")
            ->assertOk()
            ->assertJsonPath('summary.total_check_ins', 3)
            ->assertJsonPath('summary.sessions_count', 1)
            ->assertJsonPath('summary.unique_attendees', 3)
            ->assertJsonPath('summary.visitor_check_ins', 2)
            ->assertJsonPath('sessions.0.members', 1)
            ->assertJsonPath('sessions.0.visitors', 1)
            ->assertJsonPath('sessions.0.unlinked_guests', 1)
            ->assertJsonPath('sessions.0.in_person', 2)
            ->assertJsonPath('sessions.0.online', 1);

        $this->assertDatabaseHas('audit_logs', ['action' => 'reports.exported']);

        // Future date rejected
        $future = now('Asia/Manila')->addDays(2)->toDateString();
        $this->getJson("/api/v1/reports/attendance?from={$from}&to={$future}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');
    }

    public function test_membership_report_aggregates_funnel_pipeline_and_statuses_without_leaking_notes(): void
    {
        $guest = User::factory()->create()->assignRole('Guest');
        $this->actingAs($guest, 'sanctum')
            ->getJson('/api/v1/reports/membership')
            ->assertForbidden();

        $activeStatus = MemberStatus::query()->firstOrCreate(
            ['church_id' => $this->admin->church_id, 'code' => 'active'],
            ['name' => 'Active']
        );
        $memberProfile = MemberProfile::query()->create([
            'user_id' => User::factory()->create()->assignRole('Member')->id,
            'first_name' => 'Active',
            'last_name' => 'Believer',
            'email' => 'active.believer@example.test',
        ]);
        $memberProfile->member_status_id = $activeStatus->id;
        $memberProfile->date_joined = now()->subDays(1);
        $memberProfile->save();

        $visitor = VisitorProfile::recordRegistration($guest, now()->subDays(2));
        $church = ['church_id' => $this->admin->church_id];
        $revision = DB::table('membership_workflow_revisions')->insertGetId($church + [
            'label' => 'Default',
            'active' => true,
            'approved_at' => now()->subDays(5),
            'approved_by' => $this->admin->id,
        ]);
        $stage = DB::table('membership_process_stages')->insertGetId($church + [
            'revision_id' => $revision,
            'label' => 'First Time',
            'code' => 'first-time',
            'position' => 10,
            'allows_referral' => true,
        ]);
        $willingId = DB::table('visitor_willingness_events')->insertGetId($church + [
            'visitor_profile_id' => $visitor->id,
            'recorded_by' => $guest->id,
            'willing' => true,
            'confirmed_at' => now()->subDay(),
            'reason' => 'Secret personal note',
            'created_at' => now()->subDay(),
        ]);
        MembershipProcessEnrollment::query()->create([
            'visitor_profile_id' => $visitor->id,
            'revision_id' => $revision,
            'current_stage_id' => $stage,
            'status' => 'in_progress',
            'enrolled_at' => now()->subDay(),
            'enrolled_by' => $this->admin->id,
            'willingness_event_id' => $willingId,
        ]);

        $from = now('Asia/Manila')->subDays(7)->toDateString();
        $to = now('Asia/Manila')->toDateString();

        $response = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/reports/membership?from={$from}&to={$to}")
            ->assertOk()
            ->assertJsonPath('summary.active_members', 1)
            ->assertJsonPath('summary.new_visitors', 1)
            ->assertJsonPath('summary.active_enrollments', 1)
            ->assertJsonPath('funnel.0.count', 1)
            ->assertJsonPath('funnel.1.count', 1)
            ->assertJsonPath('funnel.2.count', 1)
            ->assertJsonPath('pipeline.0.label', 'First Time')
            ->assertJsonPath('pipeline.0.count', 1);

        $this->assertStringNotContainsString('Secret personal note', $response->getContent());

        // auth/me exposes reports module based on permissions
        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('modules.reports', true);

        $noReportsUser = User::factory()->create()->assignRole('Member');
        $this->actingAs($noReportsUser, 'sanctum')
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('modules.reports', false);

        $enrollmentViewer = User::factory()->create()->givePermissionTo(Access::VIEW);
        $this->actingAs($enrollmentViewer, 'sanctum')
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('modules.reports', true);
    }

    public function test_follow_up_report_aggregates_cases_channel_effectiveness_and_coverage_without_leaking_notes(): void
    {
        $guest = User::factory()->create()->assignRole('Guest');
        $this->actingAs($guest, 'sanctum')
            ->getJson('/api/v1/reports/follow-up')
            ->assertForbidden();

        $careLead = User::factory()->create()->givePermissionTo(FollowUpAccess::VIEW_STATUS);
        $memberUser = User::factory()->create()->assignRole('Member');
        $member = MemberProfile::query()->create([
            'user_id' => $memberUser->id,
            'first_name' => 'Care',
            'last_name' => 'Member',
            'email' => $memberUser->email,
        ]);

        $openCase = MemberFollowUp::query()->create([
            'member_id' => $member->id,
            'created_by' => $careLead->id,
            'triggered_at' => now()->subHours(10),
            'last_attended_at' => now()->subMonths(3),
            'window_starts_on' => now()->subMonths(2)->toDateString(),
            'window_ends_before' => now()->toDateString(),
            'status' => 'contacted',
        ]);
        DB::table('member_follow_up_attempts')->insert([
            'church_id' => $careLead->church_id,
            'member_follow_up_id' => $openCase->id,
            'contacted_by' => $careLead->id,
            'contact_method' => 'phone',
            'attempted_at' => now()->subHours(6),
            'outcome' => 'contacted',
            'notes' => 'Confidential pastoral care note',
            'created_at' => now()->subHours(6),
            'updated_at' => now()->subHours(6),
        ]);

        DB::table('attendance_monitoring_periods')->insert([
            'church_id' => $careLead->church_id,
            'certified_by' => $careLead->id,
            'starts_on' => now()->subMonths(2)->toDateString(),
            'ends_before' => now()->toDateString(),
            'reason' => 'Internal coverage certification note',
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        $from = now('Asia/Manila')->subDays(7)->toDateString();
        $to = now('Asia/Manila')->toDateString();

        $response = $this->actingAs($careLead, 'sanctum')
            ->getJson("/api/v1/reports/follow-up?from={$from}&to={$to}&export=1")
            ->assertOk()
            ->assertJsonPath('summary.open_cases', 1)
            ->assertJsonPath('summary.awaiting_first_contact', 0)
            ->assertJsonPath('summary.avg_hours_to_first_contact', 4)
            ->assertJsonPath('channel_effectiveness.0.key', 'phone')
            ->assertJsonPath('channel_effectiveness.0.attempts', 1)
            ->assertJsonPath('channel_effectiveness.0.contacted', 1)
            ->assertJsonPath('channel_effectiveness.0.contact_rate', 100)
            ->assertJsonCount(1, 'coverage_periods');

        $this->assertStringNotContainsString('Confidential pastoral care note', $response->getContent());
        $this->assertStringNotContainsString('Internal coverage certification note', $response->getContent());
        $this->assertDatabaseHas('audit_logs', ['action' => 'reports.exported']);
    }

    public function test_ministries_report_aggregates_serving_rates_and_lighthouse_sizes(): void
    {
        $guest = User::factory()->create()->assignRole('Guest');
        $this->actingAs($guest, 'sanctum')
            ->getJson('/api/v1/reports/ministries')
            ->assertForbidden();

        $m1 = MemberProfile::query()->create([
            'user_id' => User::factory()->create()->assignRole('Member')->id,
            'first_name' => 'Serving',
            'last_name' => 'One',
            'email' => 'serving.one@example.test',
        ]);
        MemberProfile::query()->create([
            'user_id' => User::factory()->create()->assignRole('Member')->id,
            'first_name' => 'Unassigned',
            'last_name' => 'Two',
            'email' => 'unassigned.two@example.test',
        ]);

        $ministry = Ministry::query()->create([
            'name' => 'Worship Team',
            'description' => 'Music and worship',
            'is_active' => true,
        ]);
        MinistryMember::query()->create([
            'ministry_id' => $ministry->id,
            'member_id' => $m1->id,
            'role' => 'Member',
            'joined_at' => now()->subDays(2)->toDateString(),
        ]);
        DB::table('member_interests')->insert([
            'church_id' => $this->admin->church_id,
            'member_id' => $m1->id,
            'ministry_id' => $ministry->id,
            'status' => 'pending',
            'expressed_at' => now()->subDay(),
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        $groupId = DB::table('community_groups')->insertGetId([
            'church_id' => $this->admin->church_id,
            'name' => 'Lighthouse Central',
            'description' => 'Central small group',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('community_group_members')->insert([
            'church_id' => $this->admin->church_id,
            'community_group_id' => $groupId,
            'member_id' => $m1->id,
            'role' => 'Member',
            'joined_at' => now()->subDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $from = now('Asia/Manila')->subDays(7)->toDateString();
        $to = now('Asia/Manila')->toDateString();

        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/reports/ministries?from={$from}&to={$to}")
            ->assertOk()
            ->assertJsonPath('summary.active_members', 2)
            ->assertJsonPath('summary.serving_members', 1)
            ->assertJsonPath('summary.serving_rate', 50)
            ->assertJsonPath('summary.lighthouse_members', 1)
            ->assertJsonPath('summary.lighthouse_rate', 50)
            ->assertJsonPath('summary.pending_interests', 1)
            ->assertJsonPath('ministries.0.name', 'Worship Team')
            ->assertJsonPath('ministries.0.active_volunteers', 1)
            ->assertJsonPath('ministries.0.pending_interests', 1)
            ->assertJsonPath('lighthouses.0.name', 'Lighthouse Central')
            ->assertJsonPath('lighthouses.0.active_members', 1);
    }
}
