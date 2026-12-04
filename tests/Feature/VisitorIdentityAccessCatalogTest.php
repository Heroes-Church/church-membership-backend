<?php

namespace Tests\Feature;

use App\Models\Church;
use App\Models\User;
use App\Models\VisitorProfile;
use Database\Seeders\RolePermissionSeeder;
use Tests\Support\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class VisitorIdentityAccessCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_identity_catalog_supports_church_scoped_custom_roles_without_default_grants(): void
    {
        $abilities = ['visitors.provision-account', 'visitors.link-account', 'visitors.view-link-history'];
        $this->seed(RolePermissionSeeder::class); // Disposable feature-test database only.
        $admin = User::factory()->create()->assignRole('Admin');
        $tester = User::factory()->create()->givePermissionTo('visitors.view');
        $church = Church::create(['name' => 'Other Test Church', 'slug' => 'identity-catalog-other']);
        $outsider = User::factory()->create(['church_id' => $church->id]);
        $foreignRole = Role::findOrCreate("church:$church->id:Other tester", 'web');
        $visitor = VisitorProfile::create(['name' => 'Catalog fixture', 'registered_at' => now()]);
        $base = '/api/v1/admin/access';

        foreach ($abilities as $ability) {
            $id = Permission::findByName($ability, 'web')->id;
            $this->assertSame($id, Permission::findOrCreate($ability, 'web')->id);
            $this->assertSame(1, Permission::where('name', $ability)->where('guard_name', 'web')->count());
            $this->assertFalse($admin->can($ability));
        }

        Sanctum::actingAs($tester);
        $this->getJson($base)->assertForbidden();
        $this->getJson("/api/v1/visitors/$visitor->id/account/history")->assertForbidden();

        Sanctum::actingAs($admin);
        $catalog = $this->getJson($base)->assertOk()->json();
        $ids = collect($catalog['permissions'])->whereIn('route', $abilities)->pluck('id')->all();
        $this->assertCount(3, $ids);
        $this->assertContains($tester->id, array_column($catalog['members'], 'id'));
        $this->assertNotContains($outsider->id, array_column($catalog['members'], 'id'));
        $this->assertNotContains($foreignRole->id, array_column($catalog['roles'], 'id'));
        $this->putJson("$base/roles/$foreignRole->id", ['permissions' => $ids])->assertNotFound();
        $this->patchJson("$base/users/$outsider->id", ['direct_permission_ids' => $ids])->assertNotFound();
        $role = $this->postJson("$base/roles", ['label' => 'Identity catalog tester'])->assertOk()->json('id');
        $this->putJson("$base/roles/$role", ['permissions' => $ids])->assertNoContent();
        $this->patchJson("$base/users/$tester->id", ['custom_role_ids' => [$role]])->assertOk();

        Sanctum::actingAs($tester->fresh());
        $effective = $this->getJson('/api/v1/auth/me')->assertOk()->json('effective_permissions');
        $this->assertEqualsCanonicalizing([...$abilities, 'visitors.view'], $effective);
        $this->getJson("/api/v1/visitors/$visitor->id/account/history")->assertOk();
    }
}
