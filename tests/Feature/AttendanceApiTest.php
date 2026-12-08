<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Church;
use App\Models\User;
use App\Services\AttendanceIdentityService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Str;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class AttendanceApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();

        $user->assignRole($role);

        return $user;
    }

    private function makeMember(): User
    {
        $member = $this->makeUser('Member');

        $member->memberProfile()->create([
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'date_of_birth' => '2000-05-10',
            'phone_number' => '+639171234567',
            'gender' => 'Prefer not to say',
        ]);

        return $member;
    }

    private function makeSession(User $admin): AttendanceSession
    {
        return AttendanceSession::query()->create([
            'title' => 'Sunday Worship',
            'status' => 'open',
            'started_at' => now(),
            'started_by' => $admin->id,
        ]);
    }

    public function test_admin_can_create_attendance_session(): void
    {
        $admin = $this->makeUser('Admin');

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/attendance/sessions', [
                'title' => 'Sunday Worship',
                'congregation' => 'english',
            ])
            ->assertCreated()
            ->assertJsonPath('session.status', 'open')
            ->assertJsonPath('session.title', 'Sunday Worship')
            ->assertJsonPath('session.session_type', 'sunday_service')
            ->assertJsonPath('session.congregation', 'english');

        $this->assertDatabaseHas('attendance_sessions', [
            'id' => $response->json('session.id'),
            'title' => 'Sunday Worship',
            'session_type' => 'sunday_service',
            'congregation' => 'english',
            'status' => 'open',
            'started_by' => $admin->id,
            'church_id' => $admin->church_id,
        ]);
    }

    public function test_admin_can_create_and_reclassify_event_attendance_sessions(): void
    {
        $admin = $this->makeUser('Admin');
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/attendance/sessions', [
                'title' => 'Community Event',
                'session_type' => 'event',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['venue']);
        $this->postJson('/api/v1/attendance/sessions', [
            'title' => 'Community Event',
            'session_type' => 'event',
            'venue' => 'Church Hall',
        ])
            ->assertCreated()
            ->assertJsonPath('session.session_type', 'event')
            ->assertJsonPath('session.venue', 'Church Hall');

        $session = $this->makeSession($admin);
        $this->patchJson("/api/v1/attendance/sessions/{$session->id}/type", [
            'session_type' => 'event',
            'venue' => 'Community Center',
        ])->assertOk()->assertJsonPath('session.session_type', 'event');

        $this->assertDatabaseHas('attendance_sessions', [
            'id' => $session->id,
            'session_type' => 'event',
            'congregation' => null,
            'venue' => 'Community Center',
        ]);
    }

    public function test_admin_can_classify_an_existing_sunday_session_by_congregation(): void
    {
        $admin = $this->makeUser('Admin');
        $session = $this->makeSession($admin);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/attendance/sessions/{$session->id}/type", [
                'session_type' => 'sunday_service',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['congregation']);

        $this->patchJson("/api/v1/attendance/sessions/{$session->id}/type", [
            'session_type' => 'sunday_service',
            'congregation' => 'tagalog',
        ])
            ->assertOk()
            ->assertJsonPath('session.session_type', 'sunday_service')
            ->assertJsonPath('session.congregation', 'tagalog');

        $this->assertDatabaseHas('attendance_sessions', [
            'id' => $session->id,
            'session_type' => 'sunday_service',
            'congregation' => 'tagalog',
        ]);
    }

    public function test_admin_can_check_in_approved_member(): void
    {
        $admin = $this->makeUser('Admin');
        $member = $this->makeMember();
        $session = $this->makeSession($admin);

        $this->actingAs($admin, 'sanctum')
            ->postJson(
                "/api/v1/attendance/sessions/{$session->id}/check-ins",
                ['user_id' => $member->id]
            )
            ->assertCreated()
            ->assertJsonPath('record.user_id', $member->id)
            ->assertJsonPath('record.check_in_method', 'manual');

        $this->assertDatabaseHas('attendance_records', [
            'attendance_session_id' => $session->id,
            'member_id' => $member->memberProfile->id,
            'church_id' => $admin->church_id,
            'checked_in_by' => $admin->id,
            'check_in_method' => 'manual',
        ]);
    }

    public function test_duplicate_check_in_is_rejected(): void
    {
        $admin = $this->makeUser('Admin');
        $member = $this->makeMember();
        $session = $this->makeSession($admin);

        $url = "/api/v1/attendance/sessions/{$session->id}/check-ins";

        $this->actingAs($admin, 'sanctum')
            ->postJson($url, [
                'user_id' => $member->id,
            ])
            ->assertCreated();

        $this->postJson($url, [
            'user_id' => $member->id,
        ])->assertStatus(409);

        $this->assertSame(
            1,
            AttendanceRecord::query()
                ->where('attendance_session_id', $session->id)
                ->where('member_id', $member->memberProfile->id)
                ->count()
        );
    }

    public function test_admin_can_close_session(): void
    {
        $admin = $this->makeUser('Admin');
        $session = $this->makeSession($admin);

        $this->actingAs($admin, 'sanctum')
            ->patchJson(
                "/api/v1/attendance/sessions/{$session->id}/close"
            )
            ->assertOk()
            ->assertJsonPath('session.status', 'closed');

        $session->refresh();

        $this->assertNotNull($session->ended_at);

        $this->assertSame(
            $admin->id,
            $session->ended_by
        );
    }

    public function test_closed_session_rejects_check_in(): void
    {
        $admin = $this->makeUser('Admin');
        $member = $this->makeMember();
        $session = $this->makeSession($admin);

        $this->actingAs($admin, 'sanctum')
            ->patchJson(
                "/api/v1/attendance/sessions/{$session->id}/close"
            )
            ->assertOk();

        $this->postJson(
            "/api/v1/attendance/sessions/{$session->id}/check-ins",
            ['user_id' => $member->id]
        )->assertStatus(409);

        $this->assertDatabaseMissing('attendance_records', [
            'attendance_session_id' => $session->id,
            'member_id' => $member->memberProfile->id,
        ]);
    }

    public function test_guest_cannot_create_attendance_session(): void
    {
        $guest = $this->makeUser('Guest');

        $this->actingAs($guest, 'sanctum')
            ->postJson('/api/v1/attendance/sessions', [
                'title' => 'Unauthorized Session',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('attendance_sessions', [
            'title' => 'Unauthorized Session',
        ]);
    }

    public function test_guest_cannot_check_in_members(): void
    {
        $admin = $this->makeUser('Admin');
        $guest = $this->makeUser('Guest');
        $member = $this->makeMember();
        $session = $this->makeSession($admin);

        $this->actingAs($guest, 'sanctum')
            ->postJson(
                "/api/v1/attendance/sessions/{$session->id}/check-ins",
                ['user_id' => $member->id]
            )
            ->assertForbidden();

        $this->assertDatabaseMissing('attendance_records', [
            'attendance_session_id' => $session->id,
            'member_id' => $member->memberProfile->id,
        ]);
    }

    public function test_unverified_member_cannot_check_in(): void
    {
        $admin = $this->makeUser('Admin');
        $member = $this->makeMember();
        $session = $this->makeSession($admin);

        $member->forceFill([
            'email_verified_at' => null,
        ])->save();

        $this->actingAs($admin, 'sanctum')
            ->postJson(
                "/api/v1/attendance/sessions/{$session->id}/check-ins",
                ['user_id' => $member->id]
            )
            ->assertUnprocessable();

        $this->assertDatabaseMissing('attendance_records', [
            'attendance_session_id' => $session->id,
            'member_id' => $member->memberProfile->id,
        ]);
    }

    public function test_member_from_another_church_is_rejected(): void
    {
        $admin = $this->makeUser('Admin');
        $member = $this->makeMember();
        $session = $this->makeSession($admin);

        $otherChurch = Church::query()->create([
            'name' => 'Other Church',
            'slug' => 'other-church',
            'is_active' => true,
        ]);

        $member = User::factory()->create(['church_id' => $otherChurch->id]);

        $this->actingAs($admin, 'sanctum')
            ->postJson(
                "/api/v1/attendance/sessions/{$session->id}/check-ins",
                ['user_id' => $member->id]
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_id');

        $this->assertDatabaseMissing('attendance_records', [
            'attendance_session_id' => $session->id,
        ]);
    }

    public function test_attendance_records_and_count_are_returned(): void
    {
        $admin = $this->makeUser('Admin');
        $member = $this->makeMember();
        $session = $this->makeSession($admin);

        $this->actingAs($admin, 'sanctum')
            ->postJson(
                "/api/v1/attendance/sessions/{$session->id}/check-ins",
                ['user_id' => $member->id]
            )
            ->assertCreated();

        $this->getJson(
            "/api/v1/attendance/sessions/{$session->id}/records"
        )
            ->assertOk()
            ->assertJsonPath('total_checked_in', 1)
            ->assertJsonPath('records.total', 1)
            ->assertJsonPath(
                'records.data.0.user.id',
                $member->id
            );
    }

    public function test_admin_can_search_sessions_and_manage_attendee_records(): void
    {
        $admin = $this->makeUser('Admin');
        $member = $this->makeMember();
        $matchingSession = $this->makeSession($admin);
        $matchingSession->update(['title' => 'English Sunday Service']);
        $otherSession = $this->makeSession($admin);
        $otherSession->update(['title' => 'Community Event']);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/attendance/sessions/{$matchingSession->id}/check-ins", ['user_id' => $member->id])
            ->assertCreated();

        $this->getJson('/api/v1/attendance/sessions?q=English')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'English Sunday Service')
            ->assertJsonPath('summary.total_sessions', 2)
            ->assertJsonPath('summary.average_attendance', 0.5);

        $recordsPath = "/api/v1/attendance/sessions/{$matchingSession->id}/records?q=".urlencode($member->name);
        $recordId = $this->getJson($recordsPath)
            ->assertOk()
            ->assertJsonPath('status', 'open')
            ->assertJsonPath('total_checked_in', 1)
            ->assertJsonCount(1, 'records.data')
            ->json('records.data.0.id');

        $this->deleteJson("/api/v1/attendance/sessions/{$matchingSession->id}/records/{$recordId}")
            ->assertOk();
        $this->assertDatabaseMissing('attendance_records', ['id' => $recordId]);
    }

    public function test_public_session_check_in_records_guest_and_honors_idempotency(): void
    {
        $admin = $this->makeUser('Admin');
        $session = $this->makeSession($admin);
        $token = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/attendance/sessions/{$session->id}/public-link")
            ->assertOk()
            ->json('token');
        $key = (string) Str::uuid();
        $payload = [
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'attendance_mode' => 'online',
        ];

        $this->postJson("/api/v1/public/attendance/{$token}", $payload, ['Idempotency-Key' => $key])
            ->assertCreated()
            ->assertJsonPath('record.guest_first_name', 'Maria')
            ->assertJsonPath('record.attendance_mode', 'online');
        $this->postJson("/api/v1/public/attendance/{$token}", $payload, ['Idempotency-Key' => $key])
            ->assertOk();

        $this->assertDatabaseHas('attendance_records', [
            'attendance_session_id' => $session->id,
            'member_id' => null,
            'guest_first_name' => 'Maria',
            'guest_last_name' => 'Santos',
            'attendance_mode' => 'online',
            'check_in_method' => 'public',
        ]);
        $this->assertSame(1, AttendanceRecord::query()->where('attendance_session_id', $session->id)->count());
    }

    public function test_recurring_public_link_creates_only_one_sunday_session(): void
    {
        $admin = $this->makeUser('Admin');
        $schedule = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/attendance/recurring-schedules', [
                'title' => 'English Sunday Service',
                'congregation' => 'english',
                'service_time' => '09:30',
            ])
            ->assertCreated()
            ->assertJsonPath('schedule.service_time', '09:30')
            ->json('schedule');
        $token = $schedule['token'];
        $this->getJson('/api/v1/attendance/recurring-schedules')
            ->assertOk()
            ->assertJsonPath('data.0.token', $token)
            ->assertJsonPath('data.0.service_time', '09:30')
            ->assertJsonPath('data.0.sessions_count', 0);

        $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00:00', 'Asia/Manila'));
        $url = "/api/v1/public/attendance/{$token}";
        $first = $this->getJson($url)
            ->assertOk()
            ->assertJsonPath('session.title', 'English Sunday Service')
            ->assertJsonPath('session.congregation', 'english')
            ->assertJsonPath('session.service_time', '09:30')
            ->json('session.id');
        $second = $this->getJson($url)->assertOk()->json('session.id');

        $this->assertSame($first, $second);
        $this->assertSame(
            1,
            AttendanceSession::query()->where('recurring_schedule_id', $schedule['id'])->count()
        );
        $createdSession = AttendanceSession::query()->findOrFail($first);
        $this->assertSame(
            CarbonImmutable::parse('2026-12-13 09:30:00', 'Asia/Manila')->utc()->format('Y-m-d H:i:s'),
            $createdSession->getRawOriginal('started_at')
        );
        $this->patchJson("/api/v1/attendance/recurring-schedules/{$schedule['id']}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('schedule.is_active', false);
        $this->getJson($url)->assertNotFound();
    }

    public function test_admin_can_delete_only_empty_non_recurring_sessions(): void
    {
        $admin = $this->makeUser('Admin');
        $emptySession = $this->makeSession($admin);
        $usedSession = $this->makeSession($admin);
        $member = $this->makeMember();
        $profile = $member->memberProfile;
        $identity = app(AttendanceIdentityService::class)->forMember($profile);
        AttendanceRecord::query()->create([
            'attendance_session_id' => $usedSession->id,
            'attendance_identity_id' => $identity->id,
            'member_id' => $profile->id,
            'checked_in_by' => $admin->id,
            'check_in_method' => 'manual',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/attendance/sessions/{$usedSession->id}")
            ->assertStatus(409);
        $this->deleteJson("/api/v1/attendance/sessions/{$emptySession->id}")
            ->assertOk();
        $this->assertDatabaseMissing('attendance_sessions', ['id' => $emptySession->id]);
        $this->assertDatabaseHas('attendance_sessions', ['id' => $usedSession->id]);
    }
}
