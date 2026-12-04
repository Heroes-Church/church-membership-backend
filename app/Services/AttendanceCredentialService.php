<?php

namespace App\Services;

use App\Models\AttendanceCredential;
use App\Models\AttendanceIdentity;
use App\Support\AuditTrail;
use App\Support\CurrentChurch;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class AttendanceCredentialService
{
    public const PREFIX = 'HCATT:v1:';

    public function issue(AttendanceIdentity $identity, ?int $issuedBy = null): array
    {
        abort_unless((int) $identity->church_id === app(CurrentChurch::class)->id(), 422, 'Attendance identity belongs to another church.');

        return DB::transaction(function () use ($identity, $issuedBy): array {
            $identity = AttendanceIdentity::query()->lockForUpdate()->findOrFail($identity->id);
            $active = AttendanceCredential::query()->where('attendance_identity_id', $identity->id)->whereNull('revoked_at')->lockForUpdate()->first();
            if ($active) {
                return ['credential' => $active, 'payload' => $this->redisplay($active), 'replacement' => false];
            }
            abort_if($identity->credentials()->exists(), 409, 'This identity has a revoked credential. Use the explicit replacement operation.');

            $payload = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $credential = $this->insertCredential($identity, $payload, $issuedBy);
            AuditTrail::record('attendance.credential_issued', $credential, [], [
                'attendance_identity_id' => $identity->id,
                'issued_at' => $credential->issued_at->toIso8601String(),
            ]);

            return ['credential' => $credential, 'payload' => $payload, 'replacement' => false];
        }, 3);
    }

    public function replace(AttendanceIdentity $identity, string $reason, ?int $actorId = null): array
    {
        abort_unless((int) $identity->church_id === app(CurrentChurch::class)->id(), 422, 'Attendance identity belongs to another church.');

        return DB::transaction(function () use ($identity, $reason, $actorId): array {
            $identity = AttendanceIdentity::query()->lockForUpdate()->findOrFail($identity->id);
            $old = AttendanceCredential::query()->where('attendance_identity_id', $identity->id)->whereNull('revoked_at')->lockForUpdate()->first();
            if (!$old) {
                $old = $identity->credentials()->orderByDesc('id')->lockForUpdate()->first();
                abort_unless($old, 409, 'Issue the initial credential before replacing it.');
            }

            if (!$old->revoked_at) {
                $old->update([
                    'revoked_at' => now(), 'revoked_by' => $actorId,
                    'revocation_reason' => $reason,
                ]);
            }
            $payload = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $new = $this->insertCredential($identity, $payload, $actorId);
            $old->update(['replaced_by_id' => $new->id]);

            AuditTrail::record('attendance.credential_replaced', $new, ['attendance_credential_id' => $old->id], [
                'attendance_identity_id' => $identity->id,
                'replacement_credential_id' => $new->id,
            ]);

            return ['credential' => $new, 'payload' => $payload, 'replacement' => true];
        }, 3);
    }

    public function revoke(AttendanceCredential $credential, string $reason, ?int $actorId = null): void
    {
        abort_unless((int) $credential->church_id === app(CurrentChurch::class)->id(), 422, 'Credential belongs to another church.');
        DB::transaction(function () use ($credential, $reason, $actorId): void {
            $locked = AttendanceCredential::query()->lockForUpdate()->findOrFail($credential->id);
            if ($locked->revoked_at !== null) {
                return;
            }
            $locked->update(['revoked_at' => now(), 'revoked_by' => $actorId, 'revocation_reason' => $reason]);
            AuditTrail::record('attendance.credential_revoked', $locked, ['revoked' => false], ['revoked' => true]);
        }, 3);
    }

    public function validate(string $payload): AttendanceCredential
    {
        if (!preg_match('/^HCATT:v1:[A-Za-z0-9_-]{43}$/D', $payload)) {
            abort(422, 'Malformed attendance credential.');
        }
        $credential = AttendanceCredential::query()->where('token_hash', hash('sha256', $payload))->first();
        if (!$credential) {
            abort(404, 'Invalid attendance credential.');
        }
        abort_unless((int) $credential->church_id === app(CurrentChurch::class)->id(), 422, 'Attendance credential belongs to another church.');
        if ($credential->revoked_at !== null) {
            abort(410, 'Attendance credential has been revoked.');
        }
        return $credential;
    }

    public function redisplay(AttendanceCredential $credential): string
    {
        abort_unless((int) $credential->church_id === app(CurrentChurch::class)->id(), 422, 'Credential belongs to another church.');
        abort_if($credential->revoked_at !== null, 410, 'Revoked attendance credentials cannot be redisplayed.');
        try {
            $payload = Crypt::decryptString($credential->encrypted_token);
        } catch (DecryptException) {
            abort(409, 'The stored attendance credential is unavailable.');
        }
        abort_unless(hash_equals($credential->token_hash, hash('sha256', $payload)), 409,
            'The stored attendance credential is unavailable.');
        return $payload;
    }

    private function insertCredential(AttendanceIdentity $identity, string $payload, ?int $issuedBy): AttendanceCredential
    {
        $credential = new AttendanceCredential();
        $credential->attendance_identity_id = $identity->id;
        $credential->church_id = $identity->church_id;
        $credential->token_hash = hash('sha256', $payload);
        $credential->encrypted_token = Crypt::encryptString($payload);
        $credential->issued_at = now();
        $credential->issued_by = $issuedBy;
        try {
            $credential->save();
        } catch (UniqueConstraintViolationException $exception) {
            throw new \RuntimeException('An active credential already exists for this attendance identity.', 0, $exception);
        }
        return $credential;
    }
}
