<?php

namespace Tests\Feature;

use App\Models\Church;
use App\Models\User;
use App\Models\VisitorProfile;
use App\Support\MembershipEnrollmentAccess as Access;
use Database\Seeders\RolePermissionSeeder;
use Tests\Support\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VisitorManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_accountless_creation_replays_and_matching_is_advisory(): void
    {
        $staff = User::factory()->create()->givePermissionTo(Access::VISITORS, Access::VISITOR_CREATE, Access::CONTACT);
        $this->actingAs($staff, 'sanctum');
        $base = '/api/v1/visitors';
        $body = ['name' => 'Fictional Visitor', 'contact_email' => 'VISITOR@example.test', 'contact_number' => '+63 999 000 0000'];
        $this->postJson($base, $body)->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $headers = ['Idempotency-Key' => 'visitor-fixture-registration-01'];
        $this->postJson($base, [], $headers)->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson($base, [...$body, 'user_id' => $staff->id], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $id = $this->postJson($base, $body, $headers)->assertCreated()
            ->assertJsonPath('data.classification', 'undetermined')->assertJsonPath('data.registered_by', $staff->id)
            ->assertJsonPath('data.email', 'visitor@example.test')->json('data.id');
        $this->postJson($base, $body, $headers)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson($base, ['name' => 'Another Visitor'], $headers)->assertConflict();
        $this->getJson($base.'/duplicate-candidates?contact_email=visitor%40example.test')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id);
        $this->postJson($base, $body, ['Idempotency-Key' => 'visitor-fixture-registration-02'])->assertCreated();
        $this->postJson($base, ['name' => 'Contact-free Visitor'], ['Idempotency-Key' => 'visitor-fixture-registration-03'])->assertCreated();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('members', 0);
        $this->assertDatabaseCount('membership_process_enrollments', 0);
        $this->assertDatabaseHas('visitor_profiles', ['id' => $id, 'user_id' => null, 'church_id' => $staff->church_id]);
        $this->assertDatabaseCount('visitor_profiles', 3);
        $this->assertSame(3, DB::table('audit_logs')->where('action', 'visitor.created')->count());

        $reader = User::factory()->create()->givePermissionTo(Access::VISITORS, Access::VISITOR_CREATE);
        $this->actingAs($reader, 'sanctum')->getJson("$base/$id")->assertOk()->assertJsonMissingPath('data.email');
        $this->getJson($base.'?q=visitor%40example.test')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson($base.'/duplicate-candidates?contact_email=visitor%40example.test')->assertForbidden();
        $this->postJson($base, $body, ['Idempotency-Key' => 'visitor-fixture-registration-04'])->assertForbidden();
        $this->postJson($base, ['name' => 'Fictional Visitor'], $headers)->assertConflict();
    }

    public function test_edit_and_archive_preserve_the_linked_account_and_existing_classification(): void
    {
        $staff = User::factory()->create()->givePermissionTo(Access::VISITORS, Access::VISITOR_UPDATE, Access::CONTACT,
            Access::VISITOR_ARCHIVE, Access::VISITOR_RESTORE);
        $account = User::factory()->create(['email' => 'signin@example.test']);
        $member = $account->memberProfile()->create(['first_name' => 'Fictional', 'last_name' => 'Linked']);
        $visitor = VisitorProfile::recordRegistration($account, now());
        $visitor->update(['classification' => 'visiting_guest']);
        $base = "/api/v1/visitors/$visitor->id";
        $this->actingAs($staff, 'sanctum')->patchJson($base, [
            'name' => 'Updated Visitor', 'contact_email' => 'private@example.test',
        ])->assertOk()->assertJsonPath('data.email', 'private@example.test');
        $this->patchJson($base, ['contact_email' => null])->assertOk()->assertJsonPath('data.email', null);
        $this->patchJson($base, ['email' => 'replacement@example.test'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->patchJson($base.'/archive', [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson($base.'/archive', ['reason' => 'Private archive reason'])->assertOk();
        $this->patchJson($base, ['name' => 'Blocked edit'])->assertConflict();
        $this->getJson('/api/v1/visitors')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/visitors?archived=1')->assertOk()->assertJsonPath('meta.total', 1);
        $reader = User::factory()->create()->givePermissionTo(Access::VISITORS);
        $this->actingAs($reader, 'sanctum')->getJson($base)->assertForbidden();
        $this->getJson('/api/v1/visitors?archived=1')->assertForbidden();
        $this->actingAs($staff, 'sanctum')->patchJson($base.'/restore', ['reason' => 'Approved restore'])
            ->assertOk()->assertJsonPath('data.classification', 'visiting_guest')->assertJsonPath('data.archived_at', null);
        $this->assertSame('signin@example.test', $account->fresh()->email);
        $this->assertTrue($account->fresh()->is_active);
        $this->assertDatabaseHas('members', ['id' => $member->id, 'user_id' => $account->id]);
        $this->assertDatabaseCount('membership_process_history', 2);
        $this->assertStringNotContainsString('Private archive reason', DB::table('audit_logs')->where('action', 'visitor.archived')->value('changes'));
    }

    public function test_cross_church_visitor_updates_are_not_found(): void
    {
        $other = Church::query()->create(['name' => 'Other Fixture', 'slug' => 'other-visitor-fixture']);
        $visitor = VisitorProfile::query()->forceCreate(['church_id' => $other->id, 'name' => 'Foreign Fixture']);
        $staff = User::factory()->create()->givePermissionTo(Access::VISITORS, Access::VISITOR_UPDATE);
        $this->actingAs($staff, 'sanctum')->patchJson("/api/v1/visitors/$visitor->id", ['name' => 'Denied'])->assertNotFound();
    }
}
