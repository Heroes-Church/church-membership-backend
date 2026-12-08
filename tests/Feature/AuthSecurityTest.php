<?php

namespace Tests\Feature;

use App\Mail\VerificationCodeMail;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Tests\Support\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;
use App\Support\CurrentChurch;

class AuthSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Mail::fake();
    }

    public function test_registration_sends_hashed_otp_and_verification_returns_token(): void
    {
        $email = 'guest@example.com';

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Guest Person',
            'email' => $email,
            'password' => 'Password123!',
            'terms_accepted' => true,
        ])->assertAccepted();

        $this->assertDatabaseMissing('users', ['email' => $email]);
        $pendingRegistration = Cache::get(
            'auth_pending_registration:'.app(CurrentChurch::class)->id().':'.$email
        );
        $this->assertIsArray($pendingRegistration);
        $this->assertNotSame('Password123!', $pendingRegistration['password']);
        $this->assertTrue(
            Hash::check('Password123!', $pendingRegistration['password'])
        );

        $mail = Mail::sent(VerificationCodeMail::class)->first();
        $this->assertNotNull($mail);

        $hashedOtp = Cache::get('auth_otp:'.app(CurrentChurch::class)->id().':'.$email);
        $this->assertIsString($hashedOtp);
        $this->assertTrue(Hash::check($mail->otp, $hashedOtp));

        $this->postJson('/api/v1/auth/verify-otp', [
            'email' => $email,
            'otp' => $mail->otp,
        ])->assertOk()
            ->assertJsonStructure(['token', 'user']);

        $user = User::query()->where('email', $email)->firstOrFail();
        $this->assertTrue($user->hasRole('Guest'));
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertNull(Cache::get('auth_otp:'.app(CurrentChurch::class)->id().':'.$email));
    }

    public function test_registration_rejects_log_mailer_instead_of_claiming_email_delivery(): void
    {
        config(['mail.default' => 'log']);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Guest Person',
            'email' => 'guest@example.com',
            'password' => 'Password123!',
            'terms_accepted' => true,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('email')
            ->assertJsonPath('errors.email.0', 'Email delivery is not configured. Set MAIL_MAILER to a working SMTP or email provider before registering.');

        $this->assertDatabaseMissing('users', ['email' => 'guest@example.com']);
        $this->assertNull(Cache::get(
            'auth_pending_registration:'.app(CurrentChurch::class)->id().':guest@example.com'
        ));
        Mail::assertNothingSent();
    }

    public function test_admin_can_read_named_authentication_events(): void
    {
        $user = User::factory()->create(['password' => 'Password123!']);
        $user->assignRole('Admin');
        $credentials = ['email' => $user->email, 'password' => 'Password123!'];
        $this->postJson('/api/v1/auth/login', array_merge($credentials, ['password' => 'incorrect']))
            ->assertUnprocessable();
        $this->postJson('/api/v1/auth/verify-otp', ['email' => $user->email, 'otp' => '000000'])
            ->assertUnprocessable();
        $token = $this->postJson('/api/v1/auth/login', $credentials)->assertOk()->json('token');
        $this->withToken($token)->getJson('/api/v1/audit-logs')->assertOk()
            ->assertJsonPath('data.0.action', 'auth.login')
            ->assertJsonPath('data.0.actor_name', $user->name)
            ->assertJsonPath('data.1.action', 'auth.otp_rejected')
            ->assertJsonPath('data.1.actor_name', null)
            ->assertJsonPath('data.2.action', 'auth.login_failed')
            ->assertJsonPath('data.2.account_name', $user->name)
            ->assertJsonPath('data.2.actor_name', null);
        $this->withToken($token)->getJson('/api/v1/audit-logs?category=accounts')->assertOk()
            ->assertJsonPath('data.0.action', 'auth.login');
        $this->withToken($token)->getJson('/api/v1/audit-logs?category=attendance')->assertOk()
            ->assertJsonCount(0, 'data');
        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.logout', 'actor_user_id' => $user->id]);
    }

    public function test_unverified_user_cannot_login(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Unverified User',
            'email' => 'unverified@example.com',
            'password' => 'Password123!',
            'terms_accepted' => true,
        ])->assertAccepted();

        $this->assertDatabaseMissing('users', [
            'email' => 'unverified@example.com',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'unverified@example.com',
            'password' => 'Password123!',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_otp_is_removed_after_five_incorrect_attempts(): void
    {
        $email = 'otp-test@example.com';

        $this->postJson('/api/v1/auth/register', [
            'name' => 'OTP Test',
            'email' => $email,
            'password' => 'Password123!',
            'terms_accepted' => true,
        ])->assertAccepted();

        $mail = Mail::sent(VerificationCodeMail::class)->first();
        $this->assertNotNull($mail);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/auth/verify-otp', [
                'email' => $email,
                'otp' => '000000',
            ])->assertUnprocessable()
                ->assertJsonValidationErrors('otp');
        }

        $this->assertNull(Cache::get('auth_otp:'.app(CurrentChurch::class)->id().':'.$email));
        $this->assertDatabaseMissing('users', ['email' => $email]);

        $this->postJson('/api/v1/auth/verify-otp', [
            'email' => $email,
            'otp' => $mail->otp,
        ])->assertTooManyRequests();
    }

    public function test_resend_otp_returns_same_public_response_for_unknown_email(): void
    {
        $response = $this->postJson('/api/v1/auth/resend-otp', [
            'email' => 'unknown@example.com',
        ])->assertAccepted();

        $response->assertExactJson([
            'message' => 'If the account exists and is not verified, a new code has been sent.',
        ]);

        Mail::assertNothingSent();
    }

    public function test_inactive_user_can_login(): void
    {
        $user = User::factory()->create([
            'email' => 'inactive@example.com',
            'password' => 'Password123!',
            'is_active' => false,
        ]);

        $response = $this->postJson(
            '/api/v1/auth/login',
            [
                'email' => $user->email,
                'password' => 'Password123!',
            ]
        );

        $response
            ->assertOk()
            ->assertJsonStructure(['token', 'user']);
    }

    public function test_inactive_user_can_access_protected_api(): void
    {
        $user = User::factory()->create([
            'is_active' => false,
        ]);

        $token = $user->createToken(
            'auth-token'
        )->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
    }

    public function test_inactive_user_can_verify_otp(): void
    {
        $email = 'inactive-otp@example.com';
        $user = User::factory()->unverified()->create([
            'email' => $email,
            'is_active' => false,
        ]);
        $otp = '123456';

        Cache::put(
            'auth_otp:'.app(CurrentChurch::class)->id().':'.$email,
            Hash::make($otp),
            now()->addMinutes(10)
        );

        $this->postJson('/api/v1/auth/verify-otp', [
            'email' => $email,
            'otp' => $otp,
        ])
            ->assertOk()
            ->assertJsonStructure(['token', 'user']);

        $this->assertNotNull(
            $user->fresh()->email_verified_at
        );
    }

    public function test_inactive_user_can_resend_otp(): void
    {
        $user = User::factory()->create([
            'email' => 'inactive-resend@example.com',
            'email_verified_at' => null,
            'is_active' => false,
        ]);

        $this->postJson('/api/v1/auth/resend-otp', [
            'email' => $user->email,
        ])->assertAccepted();

        Mail::assertSent(VerificationCodeMail::class);
    }

    public function test_active_user_can_access_protected_api(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
        ]);

        $user->assignRole('Member');

        $token = $user->createToken('test-token')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk();
    }
}
