<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VisitorProfile;
use App\Support\MembershipEnrollmentAccess as Access;
use Database\Seeders\RolePermissionSeeder;
use Tests\Support\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MembershipWorkflowRevisionTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/membership-process/revisions';

    private function draft(): array
    {
        return [
            'label' => 'Fictional revision',
            'rules' => ['allows_pause' => true, 'allows_withdrawal' => false],
            'stages' => [
                ['code' => 'first', 'label' => 'First', 'position' => 10, 'allows_referral' => false,
                    'requirements' => [['code' => 'class', 'label' => 'Class', 'required' => true, 'allows_exception' => false]]],
                ['code' => 'review', 'label' => 'Review', 'position' => 20, 'allows_referral' => true, 'requirements' => []],
            ],
            'transitions' => [['from' => 'first', 'to' => 'review']],
        ];
    }

    public function test_configuration_and_activation_are_separate_and_published_revisions_are_immutable(): void
    {
        $editor = User::factory()->create()->givePermissionTo(Access::CONFIGURE);
        $publisher = User::factory()->create()->givePermissionTo(Access::ACTIVATE);
        $base = self::BASE;
        $draft = $this->draft();
        $this->actingAs($editor, 'sanctum');
        $id = $this->postJson($base, $draft)->assertCreated()->assertJsonPath('data.version', 1)->json('data.id');
        $path = "$base/$id";
        $this->getJson($base)->assertOk()->assertJsonPath('meta.total', 1);
        $this->patchJson($path, [...$draft, 'version' => 1, 'label' => 'Edited draft'])->assertOk()->assertJsonPath('data.version', 2);
        $this->patchJson($path, [...$draft, 'version' => 1])->assertConflict();
        $this->postJson($path.'/validate')->assertOk()->assertJsonPath('data.valid', true)->assertJsonPath('data.version', 2);
        $this->postJson($path.'/activate', ['version' => 2, 'approval_reference' => 'Fictional approval'])->assertForbidden();

        $this->actingAs($publisher, 'sanctum');
        $this->postJson($base, $draft)->assertForbidden();
        $this->postJson($path.'/activate', ['version' => 2, 'approval_reference' => 'Fictional approval'])->assertConflict();
        config(['membership-enrollment.enabled' => true]);
        $this->postJson($path.'/activate', ['version' => 2])->assertUnprocessable()->assertJsonValidationErrors('approval_reference');
        $this->postJson($path.'/activate', ['version' => 2, 'approval_reference' => 'Fictional approval'])
            ->assertOk()->assertJsonPath('data.active', true)->assertJsonPath('data.approved_by', $publisher->id);
        $this->getJson($path.'/history')->assertOk()->assertJsonPath('meta.total', 3);
        $this->actingAs($editor, 'sanctum')->patchJson($path, [...$draft, 'version' => 2])->assertConflict();
        $second = $this->postJson($base, $draft)->assertCreated()->json('data.id');
        $this->actingAs($publisher, 'sanctum')->postJson("$base/$second/activate", ['version' => 1, 'approval_reference' => 'Fictional replacement'])->assertOk();
        $this->getJson($path)->assertOk()->assertJsonPath('data.active', false)->assertJsonPath('data.label', 'Edited draft');
        $this->actingAs($editor, 'sanctum')->patchJson($path, [...$draft, 'version' => 2])->assertConflict();
        $this->assertSame(1, DB::table('membership_workflow_revisions')->where('active', true)->count());
    }

    public function test_incomplete_and_invalid_transitions_are_rejected(): void
    {
        $editor = User::factory()->create()->givePermissionTo(Access::CONFIGURE);
        $this->actingAs($editor, 'sanctum');
        $draft = $this->draft();
        $this->postJson(self::BASE, [...$draft, 'transitions' => [['from' => 'review', 'to' => 'first']]])
            ->assertUnprocessable()->assertJsonValidationErrors('transitions.0');
        $id = $this->postJson(self::BASE, [...$draft, 'transitions' => []])->assertCreated()->json('data.id');
        $this->postJson(self::BASE."/$id/validate")->assertUnprocessable()->assertJsonValidationErrors('stages');
    }

    public function test_new_permissions_are_discoverable_without_automatic_grants(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create()->assignRole('Admin');
        $catalog = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/access')->assertOk()->json('permissions');
        foreach (array_keys(Access::MANAGEMENT_LABELS) as $permission) {
            $this->assertContains($permission, array_column($catalog, 'route'));
            $this->assertFalse($admin->can($permission));
        }
        $this->actingAs(User::factory()->create()->givePermissionTo(Access::CONFIGURE), 'sanctum')
            ->getJson('/api/v1/auth/me')->assertOk()->assertJsonFragment([Access::CONFIGURE]);
    }

    public function test_existing_enrollment_uses_configured_edges_from_its_pinned_revision(): void
    {
        config(['membership-enrollment.enabled' => true]);
        $staff = User::factory()->create()->givePermissionTo(
            Access::CONFIGURE, Access::ACTIVATE, Access::VISITORS, Access::CREATE,
            Access::VIEW, Access::PROGRESS, Access::VERIFY,
        );
        $this->actingAs($staff, 'sanctum');
        $draft = $this->draft();
        $draft['stages'][1]['position'] = 30;
        $draft['stages'][] = [
            'code' => 'extra', 'label' => 'Optional route stage', 'position' => 20,
            'allows_referral' => false, 'requirements' => [],
        ];
        $draft['transitions'][] = ['from' => 'first', 'to' => 'extra'];
        $draft['transitions'][] = ['from' => 'extra', 'to' => 'review'];
        $revision = $this->postJson(self::BASE, $draft)->assertCreated()->json('data');
        $this->postJson(self::BASE.'/'. $revision['id'].'/activate', ['version' => 1, 'approval_reference' => 'Fictional primary'])->assertOk();
        $visitor = VisitorProfile::recordRegistration(User::factory()->create(), now());
        $path = "/api/v1/visitors/$visitor->id";
        $consent = $this->postJson($path.'/willingness', ['willing' => true, 'confirmed_at' => now()->subMinute()->toIso8601String()])
            ->assertCreated()->json('data.id');
        $enrollment = $this->postJson($path.'/enrollments', ['willingness_event_id' => $consent])->assertCreated()->json('data');
        $secondRevision = $this->postJson(self::BASE, $this->draft())->assertCreated()->json('data.id');
        $this->postJson(self::BASE."/$secondRevision/activate", ['version' => 1, 'approval_reference' => 'Fictional successor'])->assertOk();
        [$first, $extra, $review] = $revision['stages'];
        $path = '/api/v1/membership-enrollments/'.$enrollment['id'];
        $this->postJson($path.'/verifications', ['requirement_id' => $first['requirements'][0]['id'], 'result' => 'verified'])
            ->assertCreated();
        $this->getJson($path)->assertOk()->assertJsonPath('data.available_actions.advance.next_stage_ids', [$extra['id'], $review['id']]);
        $this->postJson($path.'/transitions', ['action' => 'advance', 'expected_stage_id' => $first['id'], 'next_stage_id' => $review['id']])
            ->assertOk()->assertJsonPath('data.revision_id', $revision['id'])->assertJsonPath('data.current_stage_id', $review['id']);
    }
}
