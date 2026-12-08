<?php

namespace App\Services;

use App\Mail\VerificationCodeMail;
use App\Models\User;
use App\Models\VisitorIdentityOperation as Operation;
use App\Models\VisitorProfile;
use App\Support\AuditTrail;
use App\Support\MembershipEnrollmentAccess as Access;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class VisitorIdentityService
{
    public function provision(int $visitorId, User $actor, string $source): array
    {
        try {
            $operation = DB::transaction(function () use ($visitorId, $actor, $source) {
                $visitor = VisitorProfile::query()->lockForUpdate()->findOrFail($visitorId);
                abort_if($visitor->archived_at, 409, 'Restore the visitor before provisioning an account.');
                $email = Str::lower(trim($visitor->contact_email ?? ''));
                if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw ValidationException::withMessages(['email' => 'A valid visitor contact email is required for activation.']);
                }
                if ($visitor->user_id) {
                    $account = User::query()->lockForUpdate()->findOrFail($visitor->user_id);
                    $previous = Operation::query()->where('visitor_profile_id', $visitorId)->latest('id')->first();
                    abort_unless($account->activation_pending_at && $previous?->status === 'cancelled'
                        && $previous->purpose === 'provision' && Str::lower($account->email) === $email, 409,
                        'This visitor already has an account. A cancelled activation can only restart with the same email.');
                    return $this->start($visitor, $account, $actor, 'provision', $source, null);
                }
                abort_if(User::query()->whereRaw('LOWER(email) = ?', [$email])->exists(), 409,
                    'An account already uses this email. Review the existing account through the linking process.');
                $account = new User(['name' => $visitor->displayName(), 'email' => $email, 'password' => Str::random(64)]);
                $account->forceFill(['activation_pending_at' => now(), 'is_active' => false])->save();
                $account->assignRole(Role::findOrCreate('Guest', 'web'));
                $visitor->update(['user_id' => $account->id]);
                $this->cancelOpenLinks($visitor);
                return $this->start($visitor, $account, $actor, 'provision', $source, null);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'This email or visitor is already associated with another account. Review the existing identity.');
        }

        return ['operation' => $operation, 'delivery' => $this->sendChallenge($operation->account_id)];
    }

    public function resume(string $email): void
    {
        $id = User::query()->where('email', Str::lower($email))->whereNotNull('activation_pending_at')->value('id');
        if ($id) {
            $this->sendChallenge($id);
        }
    }

    public function resendForVisitor(int $visitorId): string
    {
        $visitor = VisitorProfile::query()->findOrFail($visitorId);
        abort_unless($visitor->user_id && !$visitor->archived_at, 409, 'This visitor has no pending activation.');
        return $this->sendChallenge($visitor->user_id);
    }

    private function sendChallenge(int $accountId): string
    {
        $key = 'visitor-activation-send:'.$accountId;
        if (RateLimiter::tooManyAttempts($key, 1)) {
            return 'retry_later';
        }

        $challenge = DB::transaction(function () use ($accountId, $key) {
            $visitor = VisitorProfile::query()->where('user_id', $accountId)->lockForUpdate()->first();
            if (! $visitor || $visitor->archived_at || RateLimiter::tooManyAttempts($key, 1)) {
                return null;
            }
            $account = User::query()->lockForUpdate()->findOrFail($accountId);
            $operation = $this->pendingProvision($visitor, $account);
            if (! $operation) {
                return null;
            }
            RateLimiter::hit($key, 60);
            $code = (string) random_int(100000, 999999);
            $digest = Hash::make($code);
            $operation->update(['challenge_digest' => $digest, 'challenge_expires_at' => now()->addMinutes(10), 'attempts' => 0]);
            return [$account->email, $code, $operation->id, $digest];
        }, 3);

        if (! $challenge) {
            return 'unavailable';
        }

        [$email, $code, $operationId, $digest] = $challenge;
        try {
            // Logging and composite mailers can write message bodies into local logs.
            $mailer = config('mail.default');
            if (! in_array(config("mail.mailers.$mailer.transport"), ['smtp', 'ses', 'ses-v2', 'postmark', 'mailgun', 'resend', 'array'], true)) {
                throw new \Symfony\Component\Mailer\Exception\TransportException('Verification mail transport unavailable.');
            }
            $activationUrl = rtrim((string) config('services.frontend.url'), '/')
                .'/activate-visitor?'.http_build_query(['email' => $email]);
            Mail::to($email)->send(new VerificationCodeMail($code, true, $activationUrl));
            return 'sent';
        } catch (TransportExceptionInterface) {
            Operation::query()->whereKey($operationId)->where('challenge_digest', $digest)
                ->update(['challenge_digest' => null, 'challenge_expires_at' => null]);
            return 'failed';
        }
    }

    public function activate(string $email, string $code, string $password): void
    {
        $this->verifyActivationChallenge($email, $code, $password);
    }

    public function confirmPendingActivation(string $email, string $code): void
    {
        $this->verifyActivationChallenge($email, $code, null);
    }

    private function verifyActivationChallenge(string $email, string $code, ?string $password): void
    {
        $success = DB::transaction(function () use ($email, $code, $password) {
            $id = User::query()->where('email', Str::lower($email))->whereNotNull('activation_pending_at')->value('id');
            if (! $id) {
                return false;
            }
            $visitor = VisitorProfile::query()->where('user_id', $id)->lockForUpdate()->first();
            if (! $visitor || $visitor->archived_at) {
                return false;
            }
            $account = User::query()->lockForUpdate()->findOrFail($id);
            $operation = $this->pendingProvision($visitor, $account);
            if (! $operation?->challenge_digest || ! $operation->challenge_expires_at?->isFuture()) {
                return false;
            }
            if (! Hash::check($code, $operation->challenge_digest)) {
                $operation->attempts++;
                if ($operation->attempts >= 5) {
                    $operation->challenge_digest = null;
                }
                $operation->save();
                return false;
            }
            if ($password === null) {
                return true;
            }
            $account->forceFill([
                'password' => $password, 'activation_pending_at' => null,
                'email_verified_at' => now(), 'is_active' => true,
            ])->save();
            $account->tokens()->delete();
            $this->complete($visitor, $operation, $account);
            return true;
        }, 3);

        if (! $success) {
            throw ValidationException::withMessages(['otp' => 'The verification code is invalid or expired. Request a new code.']);
        }
    }

    public function requestLink(int $visitorId, int $accountId, User $actor, string $source): Operation
    {
        return DB::transaction(function () use ($visitorId, $accountId, $actor, $source) {
            $visitor = VisitorProfile::query()->lockForUpdate()->findOrFail($visitorId);
            $this->requireAccountless($visitor);
            $account = User::query()->lockForUpdate()->findOrFail($accountId);
            $this->requireEligibleAccount($account);
            abort_if(Operation::query()->where('visitor_profile_id', $visitorId)->where('purpose', 'link')
                ->whereIn('status', ['requested', 'confirmed'])->where('expires_at', '>', now())->exists(),
                409, 'A linking request already exists for this visitor.');
            return $this->start($visitor, $account, $actor, 'link', $source, now()->addDays(7));
        }, 3);
    }

    public function respond(int $operationId, User $actor, bool $confirm): Operation
    {
        $operation = Operation::query()->where('account_id', $actor->id)->where('purpose', 'link')->findOrFail($operationId);
        return DB::transaction(function () use ($operation, $actor, $confirm) {
            $visitor = VisitorProfile::query()->lockForUpdate()->findOrFail($operation->visitor_profile_id);
            $this->requireAccountless($visitor);
            $account = User::query()->lockForUpdate()->findOrFail($actor->id);
            $this->requireEligibleAccount($account);
            $operation = Operation::query()->lockForUpdate()->findOrFail($operation->id);
            abort_unless($operation->status === 'requested' && $operation->expires_at->isFuture(), 409, 'This request is no longer awaiting confirmation.');
            $operation->update([
                'status' => $confirm ? 'confirmed' : 'declined',
                'confirmed_by' => $account->id, 'confirmed_at' => now(),
                'completed_at' => $confirm ? null : now(), 'completed_by' => $confirm ? null : $account->id,
            ]);
            $this->audit($visitor, $operation);
            return $operation;
        }, 3);
    }

    public function finishLink(int $visitorId, int $operationId, User $actor): Operation
    {
        try {
            return DB::transaction(function () use ($visitorId, $operationId, $actor) {
                $visitor = VisitorProfile::query()->lockForUpdate()->findOrFail($visitorId);
                $this->requireAccountless($visitor);
                $operation = Operation::query()->where('visitor_profile_id', $visitorId)->where('purpose', 'link')->findOrFail($operationId);
                $account = User::query()->lockForUpdate()->findOrFail($operation->account_id);
                $this->requireEligibleAccount($account);
                $operation = Operation::query()->lockForUpdate()->findOrFail($operationId);
                abort_unless($operation->status === 'confirmed' && $operation->expires_at->isFuture()
                    && $operation->confirmed_by === $account->id, 409, 'Current confirmation from the account holder is required.');
                $visitor->update(['user_id' => $account->id]);
                $this->complete($visitor, $operation, $actor);
                return $operation;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'The account already has a visitor profile. Separate duplicate review is required.');
        }
    }

    public function cancel(int $visitorId, int $operationId, User $actor): Operation
    {
        return DB::transaction(function () use ($visitorId, $operationId, $actor) {
            $visitor = VisitorProfile::query()->lockForUpdate()->findOrFail($visitorId);
            $operation = Operation::query()->where('visitor_profile_id', $visitorId)->lockForUpdate()->findOrFail($operationId);
            abort_unless($actor->can($operation->purpose === 'provision'
                ? Access::PROVISION_ACCOUNT
                : Access::LINK_ACCOUNT), 403);
            abort_unless(in_array($operation->status, ['pending_activation', 'requested', 'confirmed'], true), 409, 'This operation is already closed.');
            $operation->update(['status' => 'cancelled', 'completed_at' => now(), 'completed_by' => $actor->id,
                'challenge_digest' => null, 'challenge_expires_at' => null]);
            $this->audit($visitor, $operation);
            return $operation;
        }, 3);
    }

    private function pendingProvision(VisitorProfile $visitor, User $account): ?Operation
    {
        if (! $account->activation_pending_at) {
            return null;
        }
        return Operation::query()->where('visitor_profile_id', $visitor->id)->where('account_id', $account->id)
            ->where('purpose', 'provision')->where('status', 'pending_activation')->lockForUpdate()->first();
    }

    private function requireAccountless(VisitorProfile $visitor): void
    {
        abort_if($visitor->archived_at, 409, 'Restore the visitor before managing account links.');
        abort_if($visitor->user_id, 409, 'The visitor is already associated with an account.');
    }

    private function requireEligibleAccount(User $account): void
    {
        abort_unless($account->is_active && $account->email_verified_at && ! $account->activation_pending_at
            && ! $account->memberProfile()->whereNotNull('archived_at')->exists(), 409, 'Select a verified, active account.');
        abort_if(VisitorProfile::query()->where('user_id', $account->id)->exists(), 409,
            'This account already has a visitor profile. Separate duplicate review is required.');
    }

    private function start(VisitorProfile $visitor, User $account, User $actor, string $purpose, string $source, mixed $expiresAt): Operation
    {
        $operation = Operation::query()->create([
            'visitor_profile_id' => $visitor->id, 'account_id' => $account->id,
            'initiated_by' => $actor->id, 'purpose' => $purpose,
            'status' => $purpose === 'provision' ? 'pending_activation' : 'requested',
            'consent_source' => $source, 'consented_at' => now(), 'expires_at' => $expiresAt,
        ]);
        $this->audit($visitor, $operation);
        return $operation;
    }

    private function complete(VisitorProfile $visitor, Operation $operation, User $actor): void
    {
        $operation->update([
            'status' => 'completed', 'completed_at' => now(), 'completed_by' => $actor->id,
            'confirmed_at' => $operation->confirmed_at ?? now(), 'confirmed_by' => $operation->confirmed_by ?? $actor->id,
            'challenge_digest' => null, 'challenge_expires_at' => null,
        ]);
        $this->audit($visitor, $operation);
    }

    private function cancelOpenLinks(VisitorProfile $visitor): void
    {
        $links = Operation::query()->where('visitor_profile_id', $visitor->id)->where('purpose', 'link')
            ->whereIn('status', ['requested', 'confirmed'])->get();
        foreach ($links as $link) {
            $link->update(['status' => 'cancelled', 'completed_at' => now(), 'completed_by' => auth()->id()]);
            $this->audit($visitor, $link);
        }
    }

    private function audit(VisitorProfile $visitor, Operation $operation): void
    {
        AuditTrail::record('visitor.identity_'.$operation->status, $visitor, [], [
            'operation_id' => $operation->id, 'purpose' => $operation->purpose,
            'account_id' => $operation->account_id, 'staff_id' => $operation->initiated_by,
            'confirming_account_id' => $operation->confirmed_by, 'completed_by' => $operation->completed_by,
            'consent_source' => $operation->consent_source,
        ], in_array($operation->status, ['confirmed', 'declined'], true)
            || ($operation->purpose === 'provision' && $operation->status === 'completed') ? 'self_service' : 'staff');
    }
}
