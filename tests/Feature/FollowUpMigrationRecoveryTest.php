<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\User;
use App\Support\FollowUpAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class FollowUpMigrationRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private function migration()
    {
        return require database_path('migrations/2026_12_02_000001_create_member_follow_up_tables.php');
    }

    public function test_partial_schema_recovers_without_rebuilding_existing_tables_or_duplicating_permissions(): void
    {
        $staff = User::factory()->create();
        $member = $staff->memberProfile()->create(['first_name' => 'Fixture', 'last_name' => 'Member']);
        $session = AttendanceSession::query()->create([
            'title' => 'Fictional session', 'status' => 'open', 'started_at' => now(), 'started_by' => $staff->id,
        ]);
        $attendance = $session->records()->create([
            'member_id' => $member->id, 'checked_in_by' => $staff->id,
            'check_in_method' => 'manual', 'checked_in_at' => now(),
        ]);
        $coverageId = DB::table('attendance_monitoring_periods')->insertGetId([
            'church_id' => $staff->church_id, 'certified_by' => $staff->id,
            'starts_on' => '2026-01-01', 'ends_before' => '2026-02-01', 'reason' => 'Fictional coverage',
        ]);

        Schema::drop('member_follow_up_attempts');
        Schema::drop('member_follow_ups');
        $migration = $this->migration();
        $migration->up();
        $migration->up();

        $this->assertDatabaseHas('attendance_monitoring_periods', ['id' => $coverageId]);
        $this->assertDatabaseHas('members', ['id' => $member->id]);
        $this->assertDatabaseHas('attendance_records', ['id' => $attendance->id, 'member_id' => $member->id]);
        $this->assertTrue(Schema::hasTable('member_follow_up_attempts'));
        $this->assertSame(count(FollowUpAccess::PERMISSIONS), DB::table('permissions')
            ->whereIn('name', FollowUpAccess::PERMISSIONS)->count());
    }

    public function test_unexpected_partial_schema_fails_before_creating_missing_objects(): void
    {
        Schema::drop('member_follow_up_attempts');
        Schema::drop('member_follow_ups');
        Schema::table('member_follow_up_deferrals', fn ($table) => $table->string('unexpected'));

        try {
            $this->migration()->up();
            $this->fail('Expected the mismatched schema to be rejected.');
        } catch (RuntimeException $error) {
            $this->assertSame('Unexpected columns in member_follow_up_deferrals.', $error->getMessage());
        }

        $this->assertFalse(Schema::hasTable('member_follow_ups'));
    }

    public function test_protected_api_returns_json_401_without_an_accept_header(): void
    {
        $this->get('/api/v1/member-follow-ups')->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');
        $this->get('/api/v1/auth/me', ['Accept' => 'text/html'])->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');
    }
}
