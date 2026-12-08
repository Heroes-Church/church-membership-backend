<?php

namespace Tests\Feature;

use App\Mail\VerificationCodeMail;
use App\Models\Church;
use App\Models\User;
use App\Models\VisitorIdentityOperation as Operation;
use App\Models\VisitorProfile;
use App\Support\MembershipEnrollmentAccess as Access;
use Tests\Support\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class VisitorIdentityTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1';
    private const CONSENT = ['consent' => true, 'consent_source' => 'in_person'];
    private const PASSWORD = 'Fictional-Visitor-Passphrase-42';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array']);
        config(['services.frontend.url' => 'https://members.example.test']);
        Mail::fake();
    }

    private function staff(string ...$permissions): User
    {
        return User::factory()->create()->givePermissionTo(Access::VISITORS, ...$permissions);
    }

    private function visitor(array $data = []): VisitorProfile
    {
        return VisitorProfile::query()->create($data + [
            'name' => 'Fictional Visitor', 'registered_at' => now(), 'classification' => 'undetermined',
        ]);
    }

    private function path(VisitorProfile $visitor, string $action = ''): string
    {
        return self::API.'/visitors/'.$visitor->id.($action ? '/account/'.$action : '');
    }

    private function activation(string $email, string $code): array
    {
        return ['email' => $email, 'otp' => $code, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
    }

    public function test_each_contact_option_preserves_accountless_registration(): void
    {
        $staff = $this->staff(Access::VISITOR_CREATE, Access::CONTACT);
        $this->actingAs($staff, 'sanctum');
        $path = self::API.'/visitors';
        foreach ([[], ['contact_number' => '+63 991 555 0100'], ['contact_email' => 'fictional@example.test']] as $index => $contacts) {
            $payload = ['name' => 'Fictional Visitor '.$index] + $contacts;
            $headers = ['Idempotency-Key' => 'fictional-phase4h-visitor-'.$index];
            $id = $this->postJson($path, $payload, $headers)->assertCreated()
                ->assertJsonPath('data.classification', 'undetermined')->assertJsonPath('data.account_status', 'no_account')->json('data.id');
            $this->postJson($path, $payload, $headers)->assertOk()->assertJsonPath('data.id', $id);
            $this->getJson($path.'/duplicate-candidates?name='.rawurlencode($payload['name']))->assertOk()
                ->assertJsonPath('data.0.id', $id);
        }
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('members', 0);
        $this->assertDatabaseCount('membership_process_enrollments', 0);
    }

    public function test_pending_account_uses_only_its_own_challenge_and_activates_original_visitor(): void
    {
        $email = 'claim@example.test';
        $staff = $this->staff(Access::PROVISION_ACCOUNT, Access::LINK_HISTORY);
        $visitor = $this->visitor(['contact_email' => $email]);
        $this->actingAs($staff, 'sanctum')->postJson($this->path($visitor, 'provision'), self::CONSENT)->assertCreated()
            ->assertJsonPath('data.delivery', 'sent')->assertJsonPath('data.operation.status', 'pending_activation')
            ->assertJsonMissingPath('data.operation.challenge_digest');
        $account = $visitor->fresh()->user;
        $challenge = Operation::firstOrFail();
        $mail = Mail::sent(VerificationCodeMail::class)->first();
        $code = $mail->otp;
        $this->assertSame(
            'https://members.example.test/activate-visitor?email=claim%40example.test',
            $mail->activationUrl
        );
        $this->assertStringContainsString($mail->activationUrl, $mail->render());
        $this->assertTrue(Hash::check($code, $challenge->challenge_digest));
        $this->assertNotSame($code, $challenge->challenge_digest);
        $this->assertTrue($account->hasRole('Guest'));
        $this->assertFalse($account->is_active);
        $this->assertNull($account->email_verified_at);
        $this->postJson($this->path($visitor, 'provision'), self::CONSENT)->assertConflict();
        $this->getJson($this->path($visitor))->assertJsonPath('data.account_status', 'pending_activation');

        $this->actingAs($account, 'sanctum')->getJson(self::API.'/auth/me')->assertUnauthorized();
        $this->postJson(self::API.'/auth/login', ['email' => $email, 'password' => self::PASSWORD])->assertUnprocessable();
        $this->postJson(self::API.'/auth/verify-otp', ['email' => $email, 'otp' => $code])->assertUnprocessable();
        $this->postJson(self::API.'/auth/register', ['name' => 'Repeat', 'email' => $email,
            'password' => self::PASSWORD, 'terms_accepted' => true])->assertUnprocessable();

        $this->app['auth']->forgetGuards();
        $incorrect = $code === '000000' ? '111111' : '000000';
        $this->postJson(self::API.'/auth/visitor-activation/status', ['email' => $email, 'otp' => $code])
            ->assertOk()->assertExactJson(['status' => 'pending_activation']);
        $this->assertNotNull($account->fresh()->activation_pending_at);
        $url = self::API.'/auth/visitor-activation/complete';
        $this->postJson($url, $this->activation($email, $incorrect))->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->postJson($url, $this->activation($email, $code))->assertOk()->assertJsonMissingPath('token');
        $this->postJson($url, $this->activation($email, $code))->assertUnprocessable();
        $this->postJson(self::API.'/auth/login', ['email' => $email, 'password' => self::PASSWORD])->assertOk()->assertJsonStructure(['token']);
        $this->assertDatabaseHas('visitor_profiles', ['id' => $visitor->id, 'user_id' => $account->id, 'classification' => 'undetermined']);
        $this->assertDatabaseCount('visitor_profiles', 1);
        $this->assertDatabaseCount('members', 0);
        $this->assertDatabaseCount('membership_process_enrollments', 0);
        $this->assertDatabaseHas('visitor_identity_operations', ['id' => $challenge->id, 'status' => 'completed',
            'confirmed_by' => $account->id, 'challenge_digest' => null]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'visitor.identity_completed', 'subject_id' => $visitor->id]);
    }

    public function test_provisioning_rejects_missing_consent_email_duplicate_archived_and_out_of_scope_records(): void
    {
        $staff = $this->staff(Access::PROVISION_ACCOUNT);
        $account = User::factory()->create();
        $contact = ['contact_email' => 'fixture@example.test'];
        $visitor = $this->visitor($contact);
        $this->actingAs($this->staff(), 'sanctum')->postJson($this->path($visitor, 'provision'), self::CONSENT)->assertForbidden();
        $this->actingAs($staff, 'sanctum')->postJson($this->path($visitor, 'provision'), [])->assertUnprocessable();
        $this->postJson($this->path($this->visitor(), 'provision'), self::CONSENT)->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson($this->path($this->visitor(['contact_email' => strtoupper($account->email)]), 'provision'), self::CONSENT)->assertConflict();
        $this->postJson($this->path($this->visitor($contact + ['archived_at' => now()]), 'provision'), self::CONSENT)->assertConflict();
        $church = Church::create(['name' => 'Other Test Church', 'slug' => 'identity-other']);
        $foreignVisitor = new VisitorProfile(['name' => 'Fictional Foreign', 'registered_at' => now()]);
        $foreignVisitor->forceFill(['church_id' => $church->id])->save();
        $this->postJson($this->path($foreignVisitor, 'provision'), self::CONSENT)->assertNotFound();
        Mail::assertNothingSent();
    }

    public function test_failed_delivery_and_expiry_leave_retryable_state_and_rate_limits_apply(): void
    {
        $visitor = $this->visitor(['contact_email' => 'retry@example.test']);
        $staff = $this->staff(Access::PROVISION_ACCOUNT, Access::LINK_HISTORY);
        config(['mail.default' => 'log']);
        $this->actingAs($staff, 'sanctum')->postJson($this->path($visitor, 'provision'), self::CONSENT)
            ->assertCreated()->assertJsonPath('data.delivery', 'failed');
        Mail::assertNothingSent();
        $this->assertNull(Operation::firstOrFail()->challenge_digest);
        $this->travel(61)->seconds();
        config(['mail.default' => 'array']);
        $this->postJson($this->path($visitor, 'resend'))->assertOk()->assertJsonPath('data.delivery', 'sent');
        $this->postJson($this->path($visitor, 'resend'))->assertOk()->assertJsonPath('data.delivery', 'retry_later');
        $code = Mail::sent(VerificationCodeMail::class)->first()->otp;
        $this->travel(11)->minutes();
        $this->getJson($this->path($visitor, 'history'))->assertOk()->assertJsonMissingPath('data.0.challenge_digest');
        $url = self::API.'/auth/visitor-activation/complete';
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson($url, $this->activation($visitor->contact_email, $code))->assertUnprocessable();
        }
        $this->postJson($url, $this->activation($visitor->contact_email, $code))->assertTooManyRequests();
        $this->assertNotNull($visitor->fresh()->user->activation_pending_at);
    }

    public function test_linking_requires_same_church_verified_holder_confirmation_and_staff_approval(): void
    {
        $staff = $this->staff(Access::LINK_ACCOUNT, Access::LINK_HISTORY);
        $reader = $this->staff();
        $account = User::factory()->create(['name' => 'Verified Fictional Account']);
        $other = User::factory()->create();
        $church = Church::create(['name' => 'Foreign Test Church', 'slug' => 'link-other']);
        $foreign = User::factory()->create(['church_id' => $church->id]);
        $visitor = $this->visitor();
        $payload = self::CONSENT + ['account_id' => $account->id];
        $this->actingAs($reader, 'sanctum')->postJson($this->path($visitor, 'links'), $payload)->assertForbidden();
        $this->actingAs($staff, 'sanctum')->getJson($this->path($visitor, 'candidates').'?q=Fictional')->assertOk()
            ->assertJsonPath('data.0.id', $account->id)->assertJsonMissingPath('data.0.email');
        $this->postJson($this->path($visitor, 'links'), self::CONSENT + ['account_id' => $foreign->id])->assertNotFound();
        $id = $this->postJson($this->path($visitor, 'links'), $payload)->assertCreated()->json('data.id');
        $this->postJson($this->path($visitor, 'links'), $payload)->assertConflict();
        $approval = $this->path($visitor, "operations/$id/approve");
        $respond = self::API."/auth/visitor-link-requests/$id/respond";
        $this->postJson($approval)->assertConflict();
        $this->actingAs($other, 'sanctum')->postJson($respond, ['confirm' => true])->assertNotFound();
        $this->actingAs($account, 'sanctum')->getJson(self::API.'/auth/visitor-link-requests')->assertJsonPath('data.0.id', $id);
        $this->postJson($respond, ['confirm' => true])->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->postJson($respond, ['confirm' => true])->assertConflict();
        $this->postJson($approval)->assertForbidden();
        $this->actingAs($staff, 'sanctum')->postJson($approval)->assertOk()->assertJsonPath('data.status', 'completed');
        $this->postJson($approval)->assertConflict();
        $this->getJson($this->path($visitor, 'history'))->assertOk()->assertJsonPath('data.0.confirmed_by', $account->id);
        $this->postJson($this->path($this->visitor(), 'links'), $payload)->assertConflict();
        $this->assertDatabaseHas('visitor_profiles', ['id' => $visitor->id, 'user_id' => $account->id, 'classification' => 'undetermined']);
        $this->assertDatabaseCount('membership_process_enrollments', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'visitor.identity_confirmed', 'actor_user_id' => $account->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'visitor.identity_completed', 'actor_user_id' => $staff->id,
            'subject_id' => $visitor->id]);
        $this->assertDatabaseHas('visitor_identity_operations', ['id' => $id, 'status' => 'completed',
            'visitor_profile_id' => $visitor->id, 'confirmed_by' => $account->id, 'completed_by' => $staff->id]);
    }

    public function test_stale_and_cancelled_requests_cannot_be_approved(): void
    {
        $staff = $this->staff(Access::LINK_ACCOUNT);
        $account = User::factory()->create();
        $visitor = $this->visitor();
        $this->actingAs($staff, 'sanctum');
        $payload = self::CONSENT + ['account_id' => $account->id];
        $id = $this->postJson($this->path($visitor, 'links'), $payload)->assertCreated()->json('data.id');
        $this->postJson($this->path($visitor, "operations/$id/cancel"))->assertOk();
        $this->actingAs($account, 'sanctum')->postJson(self::API."/auth/visitor-link-requests/$id/respond", ['confirm' => true])->assertConflict();
        $this->actingAs($staff, 'sanctum');
        $next = $this->postJson($this->path($visitor, 'links'), $payload)->assertCreated()->json('data.id');
        $this->actingAs($account, 'sanctum')->postJson(self::API."/auth/visitor-link-requests/$next/respond", ['confirm' => true])->assertOk();
        $this->travel(8)->days();
        $this->actingAs($staff, 'sanctum')->postJson($this->path($visitor, "operations/$next/approve"))->assertConflict();
        $this->assertNull($visitor->fresh()->user_id);
    }

    public function test_cancelled_provision_requires_fresh_consent_and_reuses_original_pending_account(): void
    {
        $staff = $this->staff(Access::PROVISION_ACCOUNT, Access::LINK_HISTORY);
        $visitor = $this->visitor(['contact_email' => 'cancelled@example.test']);
        $this->actingAs($staff, 'sanctum');
        $id = $this->postJson($this->path($visitor, 'provision'), self::CONSENT)->assertCreated()->json('data.operation.id');
        $accountId = $visitor->fresh()->user_id;
        $oldCode = Mail::sent(VerificationCodeMail::class)->first()->otp;
        $this->postJson($this->path($visitor, "operations/$id/cancel"))->assertOk();
        $this->getJson($this->path($visitor))->assertJsonPath('data.account_status', 'activation_cancelled');
        $this->postJson(self::API.'/auth/visitor-activation/complete', $this->activation($visitor->contact_email, $oldCode))
            ->assertUnprocessable();
        $this->postJson($this->path($visitor, 'provision'))->assertUnprocessable();
        $this->travel(61)->seconds();
        $this->postJson($this->path($visitor, 'provision'), self::CONSENT)
            ->assertCreated()->assertJsonPath('data.delivery', 'sent')->assertJsonPath('data.operation.account_id', $accountId);
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseHas('visitor_identity_operations', ['id' => $id, 'status' => 'cancelled', 'challenge_digest' => null]);
        $this->getJson($this->path($visitor, 'history'))->assertOk()->assertJsonPath('total', 2);
    }
}
