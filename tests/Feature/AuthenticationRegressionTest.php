<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Tests\Support\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthenticationRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_administrator_login_invalid_password_and_protected_retrieval(): void
    {
        $admin = User::factory()->create(['email' => 'adminheroes@heroescims.test'])->assignRole('Admin');

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email,
            'password' => 'password',
        ]);
        $login->assertOk()->assertJsonStructure(['token', 'user']);

        $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer '.$login->json('token'),
        ])->assertOk()->assertJsonPath('user.id', $admin->id);

        $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email,
            'password' => 'not-the-password',
        ])->assertStatus(422);
    }

    public function test_member_login_and_unverified_login_behavior(): void
    {
        $member = User::factory()->create()->assignRole('Member');
        $member->memberProfile()->create(['first_name' => 'Regression', 'last_name' => 'Member']);

        $this->postJson('/api/v1/auth/login', [
            'email' => $member->email,
            'password' => 'password',
        ])->assertOk();

        $member->forceFill(['email_verified_at' => null])->save();
        $this->postJson('/api/v1/auth/login', [
            'email' => $member->email,
            'password' => 'password',
        ])->assertStatus(422);
    }

    public function test_admin_roles_permissions_and_dashboard_routes_are_authorized(): void
    {
        $admin = User::factory()->create()->assignRole('Admin');
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.id', $admin->id);
        $this->getJson('/api/v1/attendance/sessions')->assertOk();
        $this->getJson('/api/v1/audit-logs')->assertOk();
    }
}
