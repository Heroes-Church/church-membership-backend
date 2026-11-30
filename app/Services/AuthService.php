<?php

namespace App\Services;

use App\Mail\VerificationCodeMail;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use App\Support\CurrentChurch;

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

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            AuthenticationAudit::record('auth.login_failed', $user, null, 'invalid_credentials');
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if (! $user->is_active) {
            AuthenticationAudit::record('auth.login_failed', $user, null, 'inactive');
            throw ValidationException::withMessages([
                'email' => [
                    'This account is inactive. '
                    . 'Please contact the church administrator.',
                ],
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
            (! $user && ! is_array($pendingRegistration))
            || ($user && ! $user->is_active)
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

                    if ($user && $user->email_verified_at) {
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
                    } else {
                        $user->memberProfile()->delete();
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

                    return $user;
                });

                Cache::forget($this->pendingRegistrationCacheKey($data['email']));
            } elseif (! $user->email_verified_at) {
                $user->forceFill(['email_verified_at' => now()])->save();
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
            || ! $user->is_active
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
            $token = $user->createToken('auth-token')->plainTextToken;
            AuthenticationAudit::record('auth.login', $user, $user->id, $method);
            return $token;
        });
    }

    private function stageRegistration(array $registration): void
    {
        $email = $registration['email'];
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

        Mail::to($email)->send(new VerificationCodeMail($otp));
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
