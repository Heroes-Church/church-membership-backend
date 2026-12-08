<?php

namespace Tests\Feature;

use App\Models\AttendanceIdentity;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\MemberProfile;
use App\Models\User;
use App\Models\VisitorProfile;
use App\Services\AttendanceIdentityService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Str;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class VisitorAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private AttendanceSession $session;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Admin');

        $this->session = AttendanceSession::query()->create([
            'title' => 'Sunday Morning Service',
            'status' => 'open',
            'started_at' => now(),
            'started_by' => $this->admin->id,
        ]);

        $this->token = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/attendance/sessions/{$this->session->id}/public-link")
            ->assertOk()
            ->json('token');
    }

    public function test_signed_in_guest_can_self_check_in_and_see_visits_on_dashboard(): void
    {
        $guest = User::factory()->create(['name' => 'Grace Visitor'])->assignRole('Guest');
        $visitor = VisitorProfile::recordRegistration($guest, now());

        $this->actingAs($guest, 'sanctum')
            ->postJson("/api/v1/attendance/self-check-in/{$this->token}", [
                'attendance_mode' => 'in_person',
            ])
            ->assertCreated()
            ->assertJsonPath('record.attendee_type', 'visitor')
            ->assertJsonPath('record.display_name', 'Grace Visitor')
            ->assertJsonPath('record.attendance_mode', 'in_person');

        $identity = AttendanceIdentity::query()->where('visitor_profile_id', $visitor->id)->first();
        $this->assertNotNull($identity);
        $this->assertDatabaseHas('attendance_records', [
            'attendance_session_id' => $this->session->id,
            'attendance_identity_id' => $identity->id,
            'check_in_method' => 'self',
            'attendance_mode' => 'in_person',
        ]);

        // Duplicate self check-in is rejected
        $this->postJson("/api/v1/attendance/self-check-in/{$this->token}", [
            'attendance_mode' => 'online',
        ])->assertConflict();

        // Guest dashboard displays recorded visit summary
        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('attendance.total_visits', 1)
            ->assertJsonPath('attendance.latest.service', 'Sunday Morning Service');

        // When promoted to member, identity associates and carries over history
        $profile = MemberProfile::query()->create([
            'user_id' => $guest->id,
            'first_name' => 'Grace',
            'last_name' => 'Visitor',
            'email' => $guest->email,
        ]);
        $linked = app(AttendanceIdentityService::class)->forMember($profile, 'membership_approval');
        $this->assertSame($identity->id, $linked->id);
        $this->assertSame($profile->id, $linked->member_id);
    }

    public function test_signed_in_member_can_self_check_in_via_session_token(): void
    {
        $member = User::factory()->create(['name' => 'John Member'])->assignRole('Member');
        $profile = MemberProfile::query()->create([
            'user_id' => $member->id,
            'first_name' => 'John',
            'last_name' => 'Member',
            'email' => $member->email,
        ]);

        $this->actingAs($member, 'sanctum')
            ->postJson("/api/v1/attendance/self-check-in/{$this->token}", [
                'attendance_mode' => 'online',
            ])
            ->assertCreated()
            ->assertJsonPath('record.attendee_type', 'member')
            ->assertJsonPath('record.attendance_mode', 'online');

        $this->assertDatabaseHas('attendance_records', [
            'attendance_session_id' => $this->session->id,
            'member_id' => $profile->id,
            'check_in_method' => 'self',
            'attendance_mode' => 'online',
        ]);
    }

    public function test_staff_can_check_in_existing_visitor_and_quick_register_new_visitor(): void
    {
        $existingVisitor = VisitorProfile::query()->create([
            'name' => 'Walk-in Existing',
            'classification' => 'visiting_guest',
            'registered_by' => $this->admin->id,
            'registered_at' => now(),
        ]);

        // Staff with only attendance.check-in.record can check in existing visitor
        $usher = User::factory()->create()->givePermissionTo('attendance.check-in.record');
        $this->actingAs($usher, 'sanctum')
            ->postJson("/api/v1/attendance/sessions/{$this->session->id}/visitor-check-ins", [
                'visitor_profile_id' => $existingVisitor->id,
                'attendance_mode' => 'in_person',
            ])
            ->assertCreated()
            ->assertJsonPath('record.visitor_profile_id', $existingVisitor->id)
            ->assertJsonPath('record.display_name', 'Walk-in Existing');

        // Duplicate rejected
        $this->postJson("/api/v1/attendance/sessions/{$this->session->id}/visitor-check-ins", [
            'visitor_profile_id' => $existingVisitor->id,
        ])->assertConflict();

        // Usher without register permission cannot quick-register
        $this->postJson("/api/v1/attendance/sessions/{$this->session->id}/visitor-check-ins", [
            'name' => 'Brand New Walk-in',
        ])->assertForbidden();

        // Admin (has attendance.visitors.register) can quick-register and check in
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/attendance/sessions/{$this->session->id}/visitor-check-ins", [
                'name' => 'Brand New Walk-in',
                'contact_email' => 'new.walkin@example.test',
                'attendance_mode' => 'online',
            ])
            ->assertCreated()
            ->assertJsonPath('record.display_name', 'Brand New Walk-in')
            ->assertJsonPath('record.attendance_mode', 'online');

        $this->assertDatabaseHas('visitor_profiles', [
            'name' => 'Brand New Walk-in',
            'contact_email' => 'new.walkin@example.test',
        ]);

        // Session records include visitor names and search finds them
        $this->getJson("/api/v1/attendance/sessions/{$this->session->id}/records?q=Brand")
            ->assertOk()
            ->assertJsonPath('records.data.0.attendance_identity.visitor_profile.name', 'Brand New Walk-in');
    }

    public function test_staff_can_link_anonymous_public_check_in_to_new_or_existing_visitor(): void
    {
        $recordId = $this->postJson("/api/v1/public/attendance/{$this->token}", [
            'first_name' => 'Walkin',
            'last_name' => 'Guest',
            'attendance_mode' => 'in_person',
        ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated()
            ->json('record.id');

        $record = AttendanceRecord::query()->findOrFail($recordId);
        $this->assertNull($record->attendance_identity_id);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/attendance/sessions/{$this->session->id}/records/{$recordId}/link-visitor", [
                'create_visitor' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.display_name', 'Walkin Guest');

        $record->refresh();
        $this->assertNotNull($record->attendance_identity_id);
        $this->assertDatabaseHas('visitor_profiles', ['name' => 'Walkin Guest']);

        // Linking an already-linked record returns 409
        $this->postJson("/api/v1/attendance/sessions/{$this->session->id}/records/{$recordId}/link-visitor", [
            'create_visitor' => true,
        ])->assertConflict();
    }
}
