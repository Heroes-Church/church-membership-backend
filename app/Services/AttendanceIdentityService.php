<?php

namespace App\Services;

use App\Models\AttendanceIdentity;
use App\Models\MemberProfile;
use App\Models\VisitorProfile;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\CurrentChurch;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class AttendanceIdentityService
{
    public static function eligibleForOwnId(User $user): bool
    {
        return (int) $user->church_id === app(CurrentChurch::class)->id()
            && $user->is_active && $user->email_verified_at !== null
            && !$user->activation_pending_at && !$user->hasRole('Guest', 'web');
    }

    public function forMember(MemberProfile $member, string $auditSource = 'staff'): AttendanceIdentity
    {
        abort_unless((int) $member->church_id === app(\App\Support\CurrentChurch::class)->id(), 422, 'Member belongs to another church.');

        $visitorId = $member->user_id
            ? VisitorProfile::query()->where('user_id', $member->user_id)->value('id')
            : null;

        return $this->resolve(['member_id' => $member->id, 'visitor_profile_id' => $visitorId], $auditSource);
    }

    public function forVisitor(VisitorProfile $visitor): AttendanceIdentity
    {
        abort_unless((int) $visitor->church_id === app(\App\Support\CurrentChurch::class)->id(), 422, 'Visitor belongs to another church.');

        $memberId = $visitor->user_id
            ? MemberProfile::query()->where('user_id', $visitor->user_id)->value('id')
            : null;

        return $this->resolve(['member_id' => $memberId, 'visitor_profile_id' => $visitor->id]);
    }

    private function resolve(array $associations, string $auditSource = 'staff'): AttendanceIdentity
    {
        $churchId = app(\App\Support\CurrentChurch::class)->id();

        return DB::transaction(function () use ($churchId, $associations, $auditSource): AttendanceIdentity {
            if (!empty($associations['member_id'])) {
                abort_unless(MemberProfile::query()->whereKey($associations['member_id'])->where('church_id', $churchId)->exists(),
                    422, 'Member belongs to another church.');
            }
            if (!empty($associations['visitor_profile_id'])) {
                abort_unless(VisitorProfile::query()->whereKey($associations['visitor_profile_id'])->where('church_id', $churchId)->exists(),
                    422, 'Visitor belongs to another church.');
            }

            $identity = null;
            if (!empty($associations['member_id'])) {
                $identity = AttendanceIdentity::query()->lockForUpdate()->where('member_id', $associations['member_id'])->first();
            }
            if (!empty($associations['visitor_profile_id'])) {
                $visitorIdentity = AttendanceIdentity::query()->lockForUpdate()
                    ->where('visitor_profile_id', $associations['visitor_profile_id'])->first();
                abort_if($identity && $visitorIdentity && !$identity->is($visitorIdentity), 409,
                    'The member and visitor are linked to different attendance identities.');
                $identity ??= $visitorIdentity;
            }

            if ($identity) {
                foreach ($associations as $field => $id) {
                    abort_if($id && $identity->{$field} && (int) $identity->{$field} !== (int) $id, 409,
                        'This attendance identity belongs to a different profile.');
                }
                $changes = [];
                if (empty($identity->visitor_profile_id) && !empty($associations['visitor_profile_id'])) {
                    $identity->visitor_profile_id = $associations['visitor_profile_id'];
                    $changes['visitor_profile_id'] = 'linked';
                }
                if (empty($identity->member_id) && !empty($associations['member_id'])) {
                    $identity->member_id = $associations['member_id'];
                    $changes['member_id'] = 'linked';
                }
                if ($changes) {
                    try {
                        $identity->save();
                    } catch (UniqueConstraintViolationException $exception) {
                        throw new \RuntimeException('The person is already associated with another attendance identity.', 0, $exception);
                    }
                    AuditTrail::record('attendance.identity_associated', $identity, [], $changes, $auditSource);
                }
                return $identity;
            }

            for ($attempt = 0; $attempt < 20; $attempt++) {
                $reference = 'HC-' . strtoupper(substr(bin2hex(random_bytes(6)), 0, 12));
                try {
                    $identity = new AttendanceIdentity(['public_reference' => $reference]);
                    $identity->member_id = $associations['member_id'] ?? null;
                    $identity->visitor_profile_id = $associations['visitor_profile_id'] ?? null;
                    $identity->save();
                    AuditTrail::record('attendance.identity_created', $identity, [], ['member_id' => $identity->member_id, 'visitor_profile_id' => $identity->visitor_profile_id], $auditSource);
                    return $identity;
                } catch (UniqueConstraintViolationException) {
                    continue;
                }
            }

            throw new \RuntimeException('Unable to generate a unique attendance reference.');
        }, 3);
    }
}
