<?php

namespace Tests\Feature;

use App\Models\Church;
use App\Models\MemberProfile;
use App\Models\Ministry;
use App\Models\MinistryInterest;
use App\Models\MinistryMember;
use App\Models\User;
use App\Support\MinistryAccess;
use Tests\Support\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MinistryApiTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/ministries';

    private function admin(array $attributes = []): User
    {
        $user = User::factory()->create($attributes)->assignRole(Role::findOrCreate('Admin', 'web'));
        $user->givePermissionTo(MinistryAccess::CHURCH_WIDE, array_keys(MinistryAccess::LABELS));
        Sanctum::actingAs($user);
        return $user;
    }

    public function test_access_requires_authenticated_current_church_administrator(): void
    {
        $this->getJson(self::BASE)->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create()->assignRole(Role::findOrCreate('Leader', 'web')));
        $this->getJson(self::BASE)->assertForbidden();
        $this->postJson(self::BASE, ['name' => 'Blocked'])->assertForbidden();
        $this->admin(['is_active' => false]);
        $this->getJson(self::BASE)->assertForbidden();
        $church = Church::create(['name' => 'Other ministry church', 'slug' => 'ministry-api-other']);
        $this->admin(['church_id' => $church->id]);
        $this->getJson(self::BASE)->assertForbidden();
    }

    public function test_ministry_crud_search_status_and_audit(): void
    {
        $admin = $this->admin();
        $this->postJson(self::BASE, [])->assertUnprocessable()->assertJsonValidationErrors('name');
        $id = $this->postJson(self::BASE, ['name' => 'Fictional Audio', 'is_active' => false])
            ->assertCreated()->assertJsonPath('data.is_active', true)->assertJsonPath('data.active_participant_count', 0)->json('data.id');
        $this->postJson(self::BASE, ['name' => 'Fictional Audio'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $path = self::BASE.'/'.$id;
        $this->patchJson($path, ['description' => 'Fictional recording team'])->assertOk();
        $this->patchJson($path.'/status', ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->patchJson($path.'/status', ['is_active' => false])->assertOk();
        Ministry::factory()->create(['name' => 'Fictional Audio Support']);
        $this->getJson(self::BASE.'?q=audio&status=inactive&per_page=1')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('summary.total', 2)->assertJsonPath('summary.active', 1);
        $this->getJson(self::BASE.'?q=audio&per_page=1&page=2')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.current_page', 2);
        $this->getJson(self::BASE.'/999999')->assertNotFound();
        $this->deleteJson($path)->assertMethodNotAllowed();
        $this->patchJson($path.'/status', ['is_active' => true])->assertOk()->assertJsonPath('data.is_active', true);
        foreach (['created', 'updated', 'deactivated', 'activated'] as $event) {
            $this->assertSame(1, DB::table('audit_logs')->where('action', 'ministry.'.$event)
                ->where('subject_id', $id)->where('actor_user_id', $admin->id)->count());
        }
    }

    public function test_assignment_edits_end_and_rejoin_preserve_history_and_member_privacy(): void
    {
        $this->admin();
        $ministry = Ministry::factory()->create();
        $member = MemberProfile::factory()->create(['first_name' => 'Fictional', 'last_name' => 'Volunteer', 'email' => 'private@example.test']);
        $status = $member->member_status_id;
        $path = self::BASE.'/'.$ministry->id;
        $payload = ['member_id' => $member->id, 'joined_at' => '2025-01-01', 'role' => 'Assistant'];
        $this->postJson($path.'/members', ['member_id' => $member->id, 'joined_at' => '2099-01-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('joined_at');
        $id = $this->postJson($path.'/members', $payload)->assertCreated()
            ->assertJsonPath('data.member.id', $member->id)->assertJsonMissingPath('data.member.email')->json('data.id');
        $this->postJson($path.'/members', $payload)->assertConflict();
        $this->patchJson($path.'/members/'.$id, ['role' => 'Coordinator', 'member_id' => -1])->assertOk()
            ->assertJsonPath('data.role', 'Coordinator')->assertJsonPath('data.member.id', $member->id);
        $this->getJson($path)->assertOk()->assertJsonPath('data.active_participant_count', 1);
        $this->getJson($path.'/members?q=fictional%20volunteer&status=active&per_page=1')->assertOk()->assertJsonPath('meta.total', 1);
        $this->deleteJson($path.'/members/'.$id)->assertNoContent();
        $this->deleteJson($path.'/members/'.$id)->assertNoContent();
        $this->patchJson($path.'/members/'.$id, ['role' => 'Blocked'])->assertConflict();
        $this->postJson($path.'/members', $payload)->assertUnprocessable()->assertJsonValidationErrors('joined_at');
        $this->postJson($path.'/members', ['joined_at' => today()->toDateString()] + $payload)->assertCreated();
        $this->getJson($path.'/members?status=ended')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->assertDatabaseCount('member_ministries', 2);
        $this->assertSame($status, $member->fresh()->member_status_id);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'ministry.participant_ended')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'ministry.participation_updated', 'subject_id' => $id]);
    }

    public function test_interests_and_nested_resources_obey_admin_and_church_boundaries(): void
    {
        $admin = $this->admin();
        $ministry = Ministry::factory()->create();
        $other = Ministry::factory()->create();
        $inactive = Ministry::factory()->inactive()->create();
        $member = MemberProfile::factory()->create();
        $foreignChurch = Church::create(['name' => 'Other scoped church', 'slug' => 'ministry-api-foreign']);
        $foreign = $foreignChurch->ministries()->create(['name' => 'Foreign fixture ministry']);
        $payload = ['member_id' => $member->id, 'expressed_at' => '2025-01-01'];
        $path = self::BASE.'/'.$ministry->id;
        $id = $this->postJson($path.'/interests', $payload)->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->postJson($path.'/interests', $payload)->assertConflict();
        $this->patchJson($path.'/interests/'.$id, ['status' => 'unknown'])->assertUnprocessable();
        $this->patchJson($path.'/interests/'.$id, ['status' => 'accepted'])->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->patchJson($path.'/interests/'.$id, ['status' => 'accepted'])->assertOk();
        $this->patchJson($path.'/interests/'.$id, ['status' => 'pending'])->assertConflict();
        $this->patchJson($path.'/interests/'.$id, ['status' => 'declined'])->assertConflict();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'ministry.interest_status_changed')->count());
        $this->getJson($path.'/interests?status=accepted')->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertDatabaseCount('member_ministries', 0);
        $this->patchJson(self::BASE.'/'.$other->id.'/interests/'.$id, ['status' => 'withdrawn'])->assertNotFound();
        $assignment = MinistryMember::factory()->create(['ministry_id' => $ministry->id, 'member_id' => $member->id]);
        $this->deleteJson(self::BASE.'/'.$other->id.'/members/'.$assignment->id)->assertNotFound();
        $this->getJson(self::BASE.'/'.$foreign->id.'/members')->assertNotFound();
        $this->postJson(self::BASE.'/'.$inactive->id.'/members', ['member_id' => $member->id, 'joined_at' => '2025-01-01'])->assertConflict();
        $this->postJson(self::BASE.'/'.$inactive->id.'/interests', $payload)->assertConflict();
        $this->assertDatabaseHas('audit_logs', ['action' => 'ministry.interest_created', 'actor_user_id' => $admin->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ministry.interest_status_changed', 'subject_id' => $id]);
        $this->assertSame('accepted', MinistryInterest::findOrFail($id)->status);
        Sanctum::actingAs(User::factory()->create());
        $this->postJson($path.'/interests', $payload)->assertForbidden();
    }
}
