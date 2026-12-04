<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Church;
use App\Models\User;
use App\Services\AttendanceCredentialService;
use App\Services\AttendanceIdentityService;
use Database\Seeders\RolePermissionSeeder;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class AttendanceApiPhaseCTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    private function tenantUser(string $role = 'Admin'): array
    {
        $church = Church::query()->where('slug', config('church.default_slug'))->first();
        $user = User::factory()->create(['church_id' => $church->id])->assignRole($role);
        config(['church.default_slug' => $church->slug]);
        return [$church, $user];
    }

    private function memberIdentity(User $account): array
    {
        $profile = $account->memberProfile()->create(['first_name' => 'Phase', 'last_name' => 'Member']);
        $identity = app(AttendanceIdentityService::class)->forMember($profile);
        return [$profile, $identity];
    }

    public function test_member_retrieves_only_own_digital_id(): void
    {
        [, $member] = $this->tenantUser('Member');
        $member->memberProfile()->create(['first_name' => 'Phase', 'last_name' => 'Member']);
        $this->actingAs($member, 'sanctum')->getJson('/api/v1/attendance/my-id')
            ->assertOk()->assertJsonPath('data.credential_status', 'not_issued')
            ->assertJsonPath('data.qr_payload', null);
        $this->assertDatabaseCount('attendance_identities', 0);
        $this->assertDatabaseCount('attendance_credentials', 0);
        $identity = app(AttendanceIdentityService::class)->forMember($member->memberProfile()->firstOrFail());
        [, $staff] = $this->tenantUser();
        $path = '/api/v1/attendance/identities/'.$identity->id.'/credential';
        $this->postJson($path)->assertForbidden();
        $this->actingAs($staff, 'sanctum')->getJson($path)->assertOk()->assertJsonPath('data.credential_status', 'not_issued');
        $this->assertDatabaseCount('attendance_credentials', 0);
        $payload = $this->postJson($path)->assertOk()->assertJsonPath('data.credential_status', 'active')->json('data.qr_payload');
        $this->postJson($path)->assertOk()->assertJsonPath('data.qr_payload', $payload);
        $this->assertDatabaseCount('attendance_credentials', 1);

        $response = $this->actingAs($member, 'sanctum')->getJson('/api/v1/attendance/my-id')
            ->assertOk()
            ->assertJsonStructure(['data' => ['attendance_reference', 'display_name', 'classification', 'qr_payload', 'credential_status']]);
        $cacheControl = strtolower((string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('no-cache', $cacheControl);

        $this->assertSame($identity->public_reference, $response->json('data.attendance_reference'));
        $this->assertSame($payload, $response->json('data.qr_payload'));
        $this->assertArrayNotHasKey('token_hash', $response->json('data'));
        $this->assertArrayNotHasKey('encrypted_token', $response->json('data'));
    }

    public function test_staff_resolves_but_does_not_record_then_confirm_records_once(): void
    {
        [, $staff] = $this->tenantUser('Admin');
        $staff->givePermissionTo('attendance.check-in.record');
        [, $member] = $this->tenantUser('Member');
        [, $identity] = $this->memberIdentity($member);
        $session = AttendanceSession::query()->create([
            'title' => 'Sunday', 'status' => 'open', 'started_at' => now(), 'started_by' => $staff->id,
        ]);

        $issued = app(AttendanceCredentialService::class)->issue($identity, $staff->id);
        $base = '/api/v1/attendance/sessions/'.$session->id.'/qr';

        $resolved = $this->actingAs($staff, 'sanctum')->postJson($base.'/resolve', ['qr_payload' => $issued['payload']])
            ->assertOk()->assertJsonStructure(['data' => ['confirmation_reference', 'attendance_reference', 'display_name']]);

        $this->assertDatabaseCount('attendance_records', 0);
        $reference = $resolved->json('data.confirmation_reference');

        $this->postJson($base.'/confirm', ['confirmation_reference' => $reference])
            ->assertCreated()->assertJsonPath('data.check_in_method', 'qr');
        $this->postJson($base.'/confirm', ['confirmation_reference' => $reference])
            ->assertStatus(422);
        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'attendance.checked_in', 'actor_user_id' => $staff->id,
        ]);
        $audit = \Illuminate\Support\Facades\DB::table('audit_logs')->where('action', 'attendance.checked_in')->value('changes');
        $this->assertStringNotContainsString($issued['payload'], $audit);
        $this->assertStringNotContainsString($reference, $audit);
    }

    public function test_revoked_and_closed_session_are_rejected(): void
    {
        [, $staff] = $this->tenantUser('Admin');
        $staff->givePermissionTo('attendance.check-in.record', 'attendance.credentials.revoke');
        [, $member] = $this->tenantUser('Member');
        [, $identity] = $this->memberIdentity($member);
        $issued = app(AttendanceCredentialService::class)->issue($identity, $staff->id);
        $service = app(AttendanceCredentialService::class);
        $service->revoke($issued['credential'], 'Testing revocation', $staff->id);

        $session = AttendanceSession::query()->create([
            'title' => 'Closed soon', 'status' => 'open', 'started_at' => now(), 'started_by' => $staff->id,
        ]);
        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/attendance/sessions/'.$session->id.'/qr/resolve', ['qr_payload' => $issued['payload']])
            ->assertStatus(410);

        $session->update(['status' => 'closed', 'ended_at' => now(), 'ended_by' => $staff->id]);
        $this->actingAs($member, 'sanctum')->getJson('/api/v1/attendance/my-id')
            ->assertOk()->assertJsonPath('data.credential_status', 'revoked')->assertJsonPath('data.qr_payload', null);
        $path = '/api/v1/attendance/identities/'.$identity->id.'/credential';
        $this->actingAs($staff, 'sanctum')->postJson($path)->assertConflict();
        $this->assertDatabaseCount('attendance_credentials', 1);
        $active = app(AttendanceCredentialService::class)->replace($identity, 'Approved replacement', $staff->id);
        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/attendance/sessions/'.$session->id.'/qr/resolve', ['qr_payload' => $active['payload']])
            ->assertStatus(409);
    }

    public function test_own_id_rejects_ineligible_accounts_and_reports_unreadable_credentials_without_writing(): void
    {
        [, $guest] = $this->tenantUser('Guest');
        [, $member] = $this->tenantUser('Member');
        $this->actingAs($guest, 'sanctum')->getJson('/api/v1/attendance/my-id')->assertForbidden();
        $this->actingAs($member, 'sanctum')->getJson('/api/v1/attendance/my-id')->assertNotFound();
        [, $identity] = $this->memberIdentity($member);
        $credential = app(AttendanceCredentialService::class)->issue($identity)['credential'];
        $credential->forceFill(['encrypted_token' => 'unreadable fixture'])->save();
        $response = $this->getJson('/api/v1/attendance/my-id')->assertOk()
            ->assertJsonPath('data.credential_status', 'unavailable')->assertJsonPath('data.qr_payload', null);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertDatabaseCount('attendance_credentials', 1);
        $member->forceFill(['is_active' => false])->save();
        $this->actingAs($member->fresh(), 'sanctum')->getJson('/api/v1/attendance/my-id')->assertForbidden();
    }

    public function test_unauthorized_user_cannot_manage_or_scan_credentials(): void
    {
        [, $member] = $this->tenantUser('Member');
        [, $identity] = $this->memberIdentity($member);
        $session = AttendanceSession::query()->create([
            'title' => 'Private', 'status' => 'open', 'started_at' => now(), 'started_by' => $member->id,
        ]);

        $this->actingAs($member, 'sanctum')
            ->getJson('/api/v1/attendance/identities/'.$identity->id.'/credential')
            ->assertForbidden();
        $this->actingAs($member, 'sanctum')
            ->postJson('/api/v1/attendance/sessions/'.$session->id.'/qr/resolve', ['qr_payload' => 'HCATT:v1:'.str_repeat('A', 43)])
            ->assertForbidden();
    }

    public function test_manual_check_in_populates_identity_and_prevents_duplicate(): void
    {
        [, $staff] = $this->tenantUser('Admin');
        $staff->givePermissionTo('attendance.check-in.record');
        [, $member] = $this->tenantUser('Member');
        [, $identity] = $this->memberIdentity($member);
        $session = AttendanceSession::query()->create([
            'title' => 'Manual', 'status' => 'open', 'started_at' => now(), 'started_by' => $staff->id,
        ]);

        $url = '/api/v1/attendance/sessions/'.$session->id.'/check-ins';
        $this->actingAs($staff, 'sanctum')->postJson($url, ['user_id' => $member->id])
            ->assertCreated()->assertJsonPath('record.attendance_identity_id', $identity->id);
        $this->postJson($url, ['user_id' => $member->id])->assertStatus(409);
        $this->assertDatabaseCount('attendance_records', 1);
    }

    public function test_kiosk_lists_only_open_sessions_and_searches_minimal_member_data(): void
    {
        [, $staff] = $this->tenantUser();
        [, $member] = $this->tenantUser('Member');
        $member->update(['name' => 'Kiosk Search Fixture']);
        $this->memberIdentity($member);
        $open = AttendanceSession::query()->create([
            'title' => 'Open Kiosk', 'status' => 'open', 'started_at' => now(), 'started_by' => $staff->id,
        ]);
        $closed = AttendanceSession::query()->create([
            'title' => 'Closed Kiosk', 'status' => 'closed', 'started_at' => now(), 'started_by' => $staff->id,
        ]);
        $base = '/api/v1/attendance/sessions';
        $search = $base.'/'.$open->id.'/eligible-members';
        $this->actingAs($member, 'sanctum')->getJson($search.'?q=Kiosk')->assertForbidden();
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('modules.attendance_kiosk', false);

        $this->actingAs($staff, 'sanctum')->getJson('/api/v1/auth/me')
            ->assertOk()->assertJsonPath('modules.attendance_kiosk', true);
        $this->getJson($base.'?status=open')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $open->id);
        $this->getJson($search)->assertUnprocessable();
        $this->getJson($search.'?q=Kiosk')->assertOk()
            ->assertExactJson(['data' => [['id' => $member->id, 'name' => $member->name]]]);
        $this->getJson($base.'/'.$closed->id.'/eligible-members?q=Kiosk')->assertConflict();
        $this->assertDatabaseCount('attendance_records', 0);
    }

    public function test_local_demo_seed_links_checkins_without_issuing_credentials_or_rewriting_history(): void
    {
        User::factory()->create(['email' => 'admin@heroescims.test'])->assignRole('Admin');
        app()->detectEnvironment(fn () => 'local');
        try {
            $this->seed(\Database\Seeders\DemoDataSeeder::class);
            $this->assertDatabaseCount('attendance_records', 4);
            $this->assertDatabaseCount('attendance_identities', 4);
            $this->assertDatabaseCount('attendance_credentials', 0);
            $this->assertSame(4, \App\Models\AttendanceRecord::query()->whereNotNull('attendance_identity_id')->count());

            $record = \App\Models\AttendanceRecord::query()->firstOrFail();
            $record->update(['attendance_identity_id' => null, 'checked_in_at' => '2025-02-01 09:00:00']);
            $this->seed(\Database\Seeders\DemoDataSeeder::class);
            $this->assertDatabaseCount('attendance_records', 4);
            $this->assertDatabaseCount('attendance_identities', 4);
            $this->assertDatabaseCount('attendance_credentials', 0);
            $this->assertNull($record->fresh()->attendance_identity_id);
            $this->assertSame('2025-02-01 09:00:00', $record->fresh()->checked_in_at->toDateTimeString());
        } finally {
            app()->detectEnvironment(fn () => 'testing');
        }
    }
}
