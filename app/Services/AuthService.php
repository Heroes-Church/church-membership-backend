<?php

namespace App\Services;

use App\Mail\VerificationCodeMail;
use App\Models\User;
use App\Models\VisitorProfile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use App\Support\CurrentChurch;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class AuthService
{
    private const OTP_TTL_MINUTES = 10;

    private const OTP_MAX_ATTEMPTS = 5;

    /**
     * @param  array{name:string,email:string,password:string}  $data
     */
    public function register(array $data): string
    {
        $this->stageRegistration([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'member_profile' => null,
        ]);

        return $data['email'];
    }

    /**
     * @param array{
     *     email:string,
     *     password:string,
     *     first_name:string,
     *     middle_name?:string|null,
     *     last_name:string,
     *     date_of_birth:string,
     *     phone_number:string,
     *     gender:string,
     *     province?:string|null,
     *     city_municipality?:string|null,
     *     barangay?:string|null,
     *     street_address?:string|null,
     *     zip_code?:string|null
     * } $data
     */
    public function registerMember(array $data): string
    {
        $this->stageRegistration([
            'name' => implode(' ', array_filter([
                $data['first_name'],
                $data['middle_name'] ?? null,
                $data['last_name'],
            ])),
            'email' => $data['email'],
            'password' => $data['password'],
            'member_profile' => [
                'first_name' => $data['first_name'],
                'middle_name' => $data['middle_name'] ?? null,
                'last_name' => $data['last_name'],
                'date_of_birth' => $data['date_of_birth'],
                'phone_number' => $data['phone_number'],
                'gender' => $data['gender'],
                'province' => $data['province'] ?? null,
                'city_municipality' => $data['city_municipality'] ?? null,
                'barangay' => $data['barangay'] ?? null,
                'street_address' => $data['street_address'] ?? null,
                'zip_code' => $data['zip_code'] ?? null,
            ],
        ]);

        return $data['email'];
    }

    /**
     * @param  array{email:string,password:string}  $credentials
     * @return array{user:User,token:string}
     */
    public function login(array $credentials): array
    {
        $user = User::query()
            ->where('email', $credentials['email'])
            ->first();

        if ($user && ! app()->environment(['local', 'testing']) && $user->hasRole('Developer', 'web')) {
            AuthenticationAudit::record('auth.login_failed', $user, null, 'developer_role_in_production');
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if (! $user || $user->activation_pending_at || ! Hash::check($credentials['password'], $user->password)) {
            AuthenticationAudit::record('auth.login_failed', $user, null, 'invalid_credentials');
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if (! $user->email_verified_at) {
            AuthenticationAudit::record('auth.login_failed', $user, null, 'unverified');
            throw ValidationException::withMessages([
                'email' => ['Please verify your email address before signing in.'],
            ]);
        }

        $token = $this->issueToken($user, 'password');

        return [
            'user' => $user,
            'token' => $token,
        ];
    }

    /**
     * @param  array{email:string,otp:string}  $data
     * @return array{user:User,token:string}
     */
    public function verifyOtp(array $data): array
    {
        $pendingRegistration = Cache::get(
            $this->pendingRegistrationCacheKey($data['email'])
        );
        $user = User::query()
            ->where('email', $data['email'])
            ->first();

        $otpKey = $this->otpCacheKey($data['email']);
        $attemptsKey = $this->otpAttemptsCacheKey($data['email']);
        $hashedOtp = Cache::get($otpKey);

        if (
            $user?->activation_pending_at
            || $user?->email_verified_at
            || (! $user && ! is_array($pendingRegistration))
            || ! is_string($hashedOtp)
        ) {
            $this->throwInvalidOtp($user);
        }

        Cache::add(
            $attemptsKey,
            0,
            now()->addMinutes(self::OTP_TTL_MINUTES)
        );

        $attempts = Cache::increment($attemptsKey);

        if (Hash::check($data['otp'], $hashedOtp)) {
            Cache::forget($otpKey);
            Cache::forget($attemptsKey);

            if (is_array($pendingRegistration)) {
                $user = DB::transaction(function () use ($data, $pendingRegistration): User {
                    $user = User::query()
                        ->where('email', $data['email'])
                        ->lockForUpdate()
                        ->first();

                    if ($user && ($user->email_verified_at || $user->activation_pending_at)) {
                        throw ValidationException::withMessages([
                            'email' => ['This email address is already in use.'],
                        ]);
                    }

                    if ($user) {
                        $user->update([
                            'name' => $pendingRegistration['name'],
                            'password' => $pendingRegistration['password'],
                        ]);
                    } else {
                        $user = User::query()->create([
                            'name' => $pendingRegistration['name'],
                            'email' => $pendingRegistration['email'],
                            'password' => $pendingRegistration['password'],
                        ]);
                    }

                    $user->syncRoles(['Guest']);

                    if (is_array($pendingRegistration['member_profile'])) {
                        $user->memberProfile()->updateOrCreate(
                            [],
                            $pendingRegistration['member_profile']
                        );
                    }

                    AuthenticationAudit::record(
                        'account.created',
                        $user,
                        null,
                        is_array($pendingRegistration['member_profile'])
                            ? 'member_registration'
                            : 'guest_registration'
                    );

                    $user->forceFill(['email_verified_at' => now()])->save();
                    // Registration audit evidence supports backfill during a staged schema rollout.
                    if (Schema::hasTable('visitor_profiles')) {
                        VisitorProfile::recordRegistration($user, $user->email_verified_at);
                    }

                    return $user;
                });

                Cache::forget($this->pendingRegistrationCacheKey($data['email']));
            } else {
                $user = DB::transaction(function () use ($user): User {
                    $locked = User::query()->lockForUpdate()->findOrFail($user->id);
                    if ($locked->activation_pending_at || $locked->email_verified_at) {
                        $this->throwInvalidOtp($locked);
                    }
                    $locked->forceFill(['email_verified_at' => now()])->save();
                    return $locked;
                });
            }

            $token = $this->issueToken($user, 'verification_code');

            return [
                'user' => $user,
                'token' => $token,
            ];
        }

        if ($attempts >= self::OTP_MAX_ATTEMPTS) {
            Cache::forget($otpKey);
            Cache::forget($attemptsKey);
        }

        $this->throwInvalidOtp($user);
    }

    public function resendOtp(string $email): void
    {
        if (User::query()->where('email', $email)->whereNotNull('activation_pending_at')->exists()) {
            return;
        }
        $pendingRegistration = Cache::get(
            $this->pendingRegistrationCacheKey($email)
        );

        if (is_array($pendingRegistration)) {
            $this->sendOtp($email);

            return;
        }

        $user = User::query()
            ->where('email', $email)
            ->first();

        if (
            ! $user
            || $user->email_verified_at
        ) {
            return;
        }

        $this->sendOtp($user->email);
    }

    public function logout(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $user->currentAccessToken()?->delete();
            AuthenticationAudit::record('auth.logout', $user, $user->id, 'session');
        });
    }

    private function issueToken(User $user, string $method): string
    {
        return DB::transaction(function () use ($user, $method): string {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($user->activation_pending_at || $user->memberProfile()->whereNotNull('archived_at')->exists()) {
                throw ValidationException::withMessages([
                    'email' => ['This account is deactivated.'],
                ]);
            }

            $token = $user->createToken('auth-token')->plainTextToken;
            AuthenticationAudit::record('auth.login', $user, $user->id, $method);
            return $token;
        });
    }

    private function stageRegistration(array $registration): void
    {
        $email = $registration['email'];
        if (User::query()->where('email', $email)->whereNotNull('activation_pending_at')->exists()) {
            throw ValidationException::withMessages(['email' => ['This email address is already in use.']]);
        }
        $this->assertOtpDeliveryConfigured();
        $registration['password'] = Hash::make($registration['password']);

        Cache::put(
            $this->pendingRegistrationCacheKey($email),
            $registration,
            now()->addMinutes(self::OTP_TTL_MINUTES)
        );

        $this->sendOtp($email);
    }

    private function sendOtp(string $email): void
    {
        $this->assertOtpDeliveryConfigured();
        $otp = (string) random_int(100000, 999999);
        $expiresAt = now()->addMinutes(self::OTP_TTL_MINUTES);

        Cache::put(
            $this->otpCacheKey($email),
            Hash::make($otp),
            $expiresAt
        );

        Cache::put(
            $this->otpAttemptsCacheKey($email),
            0,
            $expiresAt
        );

        try {
            Mail::to($email)->send(new VerificationCodeMail($otp));
        } catch (TransportExceptionInterface $exception) {
            $error = preg_replace(
                '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',
                '[redacted-email]',
                $exception->getMessage()
            );
            $mailerPassword = (string) config("mail.mailers.".config('mail.default').".password");
            if ($mailerPassword !== '') {
                $error = str_replace($mailerPassword, '[redacted]', $error);
            }
            Log::error('OTP email delivery failed.', [
                'exception_class' => get_class($exception),
                'error' => $error,
            ]);

            Cache::forget($this->otpCacheKey($email));
            Cache::forget($this->otpAttemptsCacheKey($email));
            Cache::forget($this->pendingRegistrationCacheKey($email));

            throw ValidationException::withMessages([
                'email' => ['Unable to deliver the verification email. Ask the administrator to check mail settings and try again.'],
            ]);
        }
    }

    private function assertOtpDeliveryConfigured(): void
    {
        $mailer = (string) config('mail.default');
        $transport = config("mail.mailers.$mailer.transport");
        $deliverableTransports = ['smtp', 'ses', 'ses-v2', 'postmark', 'mailgun', 'resend'];

        if (
            in_array($transport, $deliverableTransports, true)
            || ($transport === 'array' && app()->environment('testing'))
        ) {
            return;
        }

        throw ValidationException::withMessages([
            'email' => ['Email delivery is not configured. Set MAIL_MAILER to a working SMTP or email provider before registering.'],
        ]);
    }

    private function throwInvalidOtp(?User $user): never
    {
        AuthenticationAudit::record('auth.otp_rejected', $user, null, 'invalid_or_expired');
        throw ValidationException::withMessages([
            'otp' => ['The verification code is invalid or expired.'],
        ]);
    }

    private function otpCacheKey(string $email): string
        {
            return 'auth_otp:'.app(CurrentChurch::class)->id().':'.strtolower($email);
        }

        private function otpAttemptsCacheKey(string $email): string
        {
            return 'auth_otp_attempts:'.app(CurrentChurch::class)->id().':'.strtolower($email);
        }

        private function pendingRegistrationCacheKey(string $email): string
        {
            return 'auth_pending_registration:'.app(CurrentChurch::class)->id().':'.strtolower($email);
        }
}
