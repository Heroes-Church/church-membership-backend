<?php

namespace Tests\Feature;

use App\Models\Church;
use App\Models\Ministry;
use App\Models\MinistryRoleAssignment;
use App\Models\User;
use App\Support\MinistryAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class MinistryReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private const PREVIEW = ['--role' => 'Admin', '--module' => 'ministries'];
    private const APPLY = self::PREVIEW + [
        '--apply' => true, '--ack-global' => true, '--expected-database' => ':memory:',
    ];

    public function test_reconciliation_restores_directory_only_and_preserves_custom_and_persisted_grants(): void
    {
        $this->assertSame(14, Permission::query()->where('guard_name', 'web')->where('name', 'like', 'ministries.%')->count());
        $this->assertDatabaseCount('role_has_permissions', 0);

        $ministry = Ministry::factory()->create();
        $foreignChurch = Church::create(['name' => 'Other church', 'slug' => 'reconciliation-other']);
        $foreign = $foreignChurch->ministries()->create(['name' => 'Foreign ministry']);
        $adminRole = Role::findOrCreate('Admin', 'web');
        $admin = User::factory()->create()->assignRole($adminRole);
        $foreignAdmin = User::factory()->create(['church_id' => $foreignChurch->id])->assignRole($adminRole);

        $adminRole->givePermissionTo(Permission::findOrCreate('profile.fixture-extra', 'web'));
        $customRole = Role::findOrCreate('church:'.$admin->church_id.':Reader', 'web')->givePermissionTo('ministries.view');
        $leader = User::factory()->create()->assignRole($customRole);
        MinistryRoleAssignment::create(['ministry_id' => $ministry->id, 'user_id' => $leader->id, 'role_id' => $customRole->id]);

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('can_access_ministries', false)->assertJsonPath('modules.ministries', false);
        $this->getJson('/api/v1/ministries')->assertForbidden();

        $this->artisan('rbac:reconcile', self::PREVIEW)
            ->expectsOutput('Missing baseline grants: ministries.view, ministries.church-wide')
            ->assertSuccessful();
        $this->artisan('rbac:reconcile', self::PREVIEW + ['--apply' => true])->assertFailed();
        $this->artisan('rbac:reconcile', array_replace(self::PREVIEW, ['--role' => 'Developer']))->assertFailed();
        $this->assertDatabaseCount('role_has_permissions', 2);
        $this->assertDatabaseCount('audit_logs', 0);

        $this->artisan('rbac:reconcile', self::APPLY)->assertSuccessful();
        $this->artisan('rbac:reconcile', self::APPLY)->expectsOutput('No grants changed.')->assertSuccessful();
        $this->assertEqualsCanonicalizing(
            ['profile.fixture-extra', 'ministries.view', MinistryAccess::CHURCH_WIDE],
            $adminRole->fresh()->permissions->pluck('name')->all(),
        );
        $this->assertSame(['ministries.view'], $customRole->fresh()->permissions->pluck('name')->all());

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertDatabaseCount('model_has_roles', 3);
        $this->assertDatabaseCount('ministry_role_assignments', 1);
        $this->assertDatabaseCount('role_has_permissions', 4);
        $this->assertDatabaseCount('audit_logs', 1);
        $log = DB::table('audit_logs')->where('action', 'rbac.role_permissions_reconciled')->sole();
        $changes = json_decode($log->changes, true, flags: JSON_THROW_ON_ERROR);
        $this->assertNull($log->actor_user_id);
        $this->assertSame($admin->church_id, $log->church_id);
        $this->assertSame('roles', $log->subject_type);
        $this->assertSame($adminRole->id, $log->subject_id);
        $this->assertSame('cli_rbac_reconcile', $changes['source']);
        $this->assertSame(['profile.fixture-extra'], $changes['before']['permissions']);
        $this->assertSame(['ministries.view', MinistryAccess::CHURCH_WIDE], $changes['after']['grants_added']);
        $this->assertSame(2, $changes['after']['affected_account_count']);

        Sanctum::actingAs($admin->fresh());
        $this->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('can_access_ministries', true)->assertJsonPath('modules.ministries', true);
        $this->getJson('/api/v1/ministries')->assertOk()->assertJsonPath('meta.total', 1);
        $capabilities = $this->getJson('/api/v1/ministries/'.$ministry->id)->assertOk()->json('capabilities');
        $this->assertFalse($capabilities['ministries.leaders.assign']);
        $this->getJson('/api/v1/ministries/'.$foreign->id)->assertNotFound();
        $this->postJson('/api/v1/ministries', ['name' => 'Unapproved creation'])->assertForbidden();

        Sanctum::actingAs($foreignAdmin->fresh());
        $this->getJson('/api/v1/ministries')->assertForbidden();

        Sanctum::actingAs($leader->fresh());
        $unassigned = Ministry::factory()->create();
        $this->getJson('/api/v1/ministries')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/ministries/'.$unassigned->id)->assertForbidden();

        $revert = ['--revert' => $changes['after']['operation']];
        $this->artisan('rbac:reconcile', self::PREVIEW + $revert)->assertSuccessful();
        $this->assertDatabaseCount('role_has_permissions', 4);
        $this->artisan('rbac:reconcile', self::APPLY + $revert)->assertSuccessful();
        $this->artisan('rbac:reconcile', self::APPLY + $revert)->assertFailed();
        $this->assertSame(['profile.fixture-extra'], $adminRole->fresh()->permissions->pluck('name')->all());
        $this->assertDatabaseCount('audit_logs', 2);
        $this->assertDatabaseCount('model_has_roles', 3);
    }

    public function test_seeding_does_not_expand_intentionally_restricted_existing_admin(): void
    {
        $role = Role::findOrCreate('Admin', 'web');
        $role->givePermissionTo(Permission::findOrCreate('profile.fixture-extra', 'web'));
        $admin = User::factory()->create()->assignRole($role);

        $this->seed(RolePermissionSeeder::class);
        $this->assertSame(['profile.fixture-extra'], $role->fresh()->permissions->pluck('name')->all());

        $admin->givePermissionTo('ministries.view');
        Sanctum::actingAs($admin->fresh());
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('modules.ministries', false);
        $this->getJson('/api/v1/ministries')->assertForbidden();
    }

    public function test_partial_ministry_schema_disables_both_navigation_and_directory(): void
    {
        $role = Role::findOrCreate('Admin', 'web')->givePermissionTo('ministries.view', MinistryAccess::CHURCH_WIDE);
        $admin = User::factory()->create()->assignRole($role);
        Sanctum::actingAs($admin);

        Schema::shouldReceive('getCurrentSchemaListing')->andReturn(['main']);
        Schema::shouldReceive('getTableListing')->with(['main'], false)
            ->andReturn(['ministries', 'member_ministries', 'ministry_role_assignments']);

        $this->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('can_access_ministries', false)->assertJsonPath('modules.ministries', false);
        $this->getJson('/api/v1/ministries')->assertForbidden();
    }

    public function test_developer_uses_standard_ministry_authentication_scope_and_business_rules(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $developer = User::factory()->create()->assignRole('Developer');
        $local = Ministry::factory()->create(['is_active' => false]);
        $foreign = Church::create(['name' => 'Other church', 'slug' => 'developer-boundary'])
            ->ministries()->create(['name' => 'Foreign ministry']);
        $member = \App\Models\MemberProfile::factory()->create();
        $this->getJson('/api/v1/ministries/'.$local->id)->assertUnauthorized();

        $token = $this->postJson('/api/v1/auth/login', [
            'email' => $developer->email, 'password' => 'password',
        ])->assertOk()->json('token');
        $this->withToken($token);

        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('modules.ministries', true);
        $this->getJson('/api/v1/ministries/'.$local->id)->assertOk();
        $this->getJson('/api/v1/ministries/'.$foreign->id)->assertNotFound();
        $this->getJson('/api/v1/ministries/'.$local->id.'/role-assignments/options?q=Test')->assertForbidden();
        $this->postJson('/api/v1/ministries/'.$local->id.'/members', [
            'member_id' => $member->id, 'joined_at' => today()->toDateString(),
        ])->assertConflict();

        $updated = $this->postJson('/api/v1/ministries', ['name' => 'Fixture ministry'])->assertCreated();
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'ministry.created', 'actor_user_id' => $developer->id,
            'church_id' => $developer->church_id, 'subject_id' => $updated->json('data.id'),
        ]);
    }
}
