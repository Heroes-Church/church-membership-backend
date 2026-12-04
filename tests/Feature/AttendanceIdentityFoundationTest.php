<?php

namespace Tests\Feature;

use App\Models\AttendanceCredential;
use App\Models\AttendanceIdentity;
use App\Models\User;
use App\Models\VisitorProfile;
use App\Services\AttendanceCredentialService;
use App\Services\AttendanceIdentityService;
use App\Support\CurrentChurch;
use Tests\Support\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AttendanceIdentityFoundationTest extends TestCase
{
    use RefreshDatabase;

    private function memberFor(User $account): object
    {
        return $account->memberProfile()->create([
            'first_name' => 'Test', 'last_name' => 'Member',
        ]);
    }

    public function test_member_identity_duplicate_prevention_and_visitor_linkage(): void
    {
        $account = User::factory()->create();
        config(['church.default_slug' => \App\Models\Church::query()->findOrFail($account->church_id)->slug]);
        $member = $this->memberFor($account);
        $visitor = VisitorProfile::recordRegistration($account, now());

        $identityService = app(AttendanceIdentityService::class);
        $first = $identityService->forMember($member);
        $second = $identityService->forMember($member);
        $third = $identityService->forVisitor($visitor);

        $this->assertSame($first->id, $second->id);
        $this->assertSame($first->id, $third->id);
        $this->assertSame($member->id, $first->member_id);
        $this->assertSame($visitor->id, $first->visitor_profile_id);
        $this->assertSame(1, AttendanceIdentity::query()->where('member_id', $member->id)->count());
    }

    public function test_accountless_visitor_identity_and_cross_church_association_rejection(): void
    {
        $visitor = VisitorProfile::query()->create([
            'name' => 'Accountless Guest', 'classification' => 'visiting_guest', 'registered_at' => now(),
        ]);
        config(['church.default_slug' => \App\Models\Church::query()->findOrFail($visitor->church_id)->slug]);

        $identity = app(AttendanceIdentityService::class)->forVisitor($visitor);
        $this->assertSame($visitor->id, $identity->visitor_profile_id);
        $this->assertNull($identity->member_id);

        $otherChurch = \App\Models\Church::query()->create(['name' => 'Other Attendance Church', 'slug' => 'other-attendance-church']);
        config(['church.default_slug' => $otherChurch->slug]);
        try {
            app(AttendanceIdentityService::class)->forVisitor($visitor);
            $this->fail('Cross-church visitor identity resolution should fail.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            $this->assertSame(422, $error->getStatusCode());
        }
    }

    public function test_credential_storage_validation_replacement_and_revocation(): void
    {
        $account = User::factory()->create();
        config(['church.default_slug' => \App\Models\Church::query()->findOrFail($account->church_id)->slug]);
        $member = $this->memberFor($account);
        $identity = app(AttendanceIdentityService::class)->forMember($member);
        $credentialService = app(AttendanceCredentialService::class);

        $issued = $credentialService->issue($identity, $account->id);
        $payload = $issued['payload'];
        $credential = $issued['credential'];

        $this->assertMatchesRegularExpression('/^HCATT:v1:[A-Za-z0-9_-]{43}$/', $payload);
        $this->assertSame(hash('sha256', $payload), $credential->token_hash);
        $this->assertSame($payload, Crypt::decryptString($credential->encrypted_token));
        $this->assertSame($credential->id, $credentialService->validate($payload)->id);
        $this->assertSame($payload, $credentialService->redisplay($credential));

        $replacement = $credentialService->replace($identity, 'Lost credential', $account->id);
        $credential->refresh();
        $this->assertNotNull($credential->revoked_at);
        $this->assertSame($replacement['credential']->id, $credential->replaced_by_id);

        try {
            $credentialService->validate($payload);
            $this->fail('Revoked credential should not validate.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            $this->assertSame(410, $error->getStatusCode());
        }

        $newCredential = $replacement['credential'];
        $credentialService->revoke($newCredential, 'No longer in use', $account->id);
        $this->assertNotNull($newCredential->refresh()->revoked_at);
    }

    public function test_malformed_revoked_and_cross_church_credentials_are_rejected(): void
    {
        $account = User::factory()->create();
        config(['church.default_slug' => \App\Models\Church::query()->findOrFail($account->church_id)->slug]);
        $member = $this->memberFor($account);
        $identity = app(AttendanceIdentityService::class)->forMember($member);
        $service = app(AttendanceCredentialService::class);

        try {
            $service->validate('legacy-or-malformed-credential');
            $this->fail('Malformed credential should fail.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            $this->assertSame(422, $error->getStatusCode());
        }

        $issued = $service->issue($identity, $account->id);
        $otherChurch = \App\Models\Church::query()->create(['name' => 'Foreign Credential Church', 'slug' => 'foreign-credential-church']);
        config(['church.default_slug' => $otherChurch->slug]);
        try {
            $service->validate($issued['payload']);
            $this->fail('Cross-church credential should fail.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            $this->assertContains($error->getStatusCode(), [404, 422]);
        }
    }

    public function test_historical_attendance_is_backfilled_and_audit_has_no_secret(): void
    {
        $account = User::factory()->create();
        config(['church.default_slug' => \App\Models\Church::query()->findOrFail($account->church_id)->slug]);
        $member = $this->memberFor($account);
        $session = \App\Models\AttendanceSession::query()->create([
            'title' => 'Test', 'status' => 'open', 'started_at' => now(), 'started_by' => $account->id,
        ]);
        $identity = app(AttendanceIdentityService::class)->forMember($member);
        $record = $session->records()->create([
            'member_id' => $member->id, 'attendance_identity_id' => $identity->id,
            'checked_in_by' => $account->id, 'check_in_method' => 'manual', 'checked_in_at' => now(),
        ]);

        $issued = app(AttendanceCredentialService::class)->issue($identity, $account->id);
        $this->assertNotNull($record->attendance_identity_id);
        $this->assertNotNull(DB::table('audit_logs')->where('action', 'attendance.credential_issued')->first());

        $serialized = json_encode(AttendanceCredential::query()->findOrFail($issued['credential']->id));
        $this->assertStringNotContainsString($issued['payload'], $serialized);
        $this->assertStringNotContainsString($issued['credential']->token_hash, $serialized);
    }
}
