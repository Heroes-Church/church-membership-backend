<?php

namespace App\Services;

use App\Models\MemberProfile;
use App\Models\MemberStatus;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\CurrentChurch;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

class MemberRecordService
{
    public function create(array $data): MemberProfile
    {
        $churchId = app(CurrentChurch::class)->id();

        return DB::transaction(function () use ($data, $churchId): MemberProfile {
            $user = null;

            if (!empty($data['user_id'])) {
                $user = User::query()
                    ->whereKey($data['user_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless((int) $user->church_id === $churchId, 404, 'User not found.');
                abort_if($user->memberProfile()->where('church_id', $churchId)->exists(), 409, 'Member profile already exists.');
            }

            $status = MemberStatus::query()
                ->where('church_id', $churchId)
                ->where('code', 'unclassified')
                ->first();

            abort_if($status === null, 422, 'The unclassified member status is not configured.');

            $profile = MemberProfile::query()->create([
                'church_id' => $churchId,
                'user_id' => $user?->id,
                'member_status_id' => $status->id,
                'family_group_id' => $data['family_group_id'] ?? null,
                'first_name' => $data['first_name'],
                'middle_name' => $data['middle_name'] ?? null,
                'last_name' => $data['last_name'],
                'date_of_birth' => $data['date_of_birth'],
                'gender' => $data['gender'],
                'phone_number' => $data['phone_number'],
                'email' => $data['email'] ?? $user?->email,
                'province' => $data['province'] ?? null,
                'city_municipality' => $data['city_municipality'] ?? null,
                'barangay' => $data['barangay'] ?? null,
                'street_address' => $data['street_address'] ?? null,
                'zip_code' => $data['zip_code'] ?? null,
            ]);

            AuditTrail::record('member.created', $profile, [], [
                'user_id' => $profile->user_id,
                'family_group_id' => $profile->family_group_id,
                'member_status' => 'unclassified',
                'membership_approved' => false,
            ]);

            return $profile->load([
                'user', 'familyGroup', 'membershipStatus',
                'attendanceIdentity.activeCredential', 'attendanceIdentity.latestCredential',
                'archivedBy', 'restoredBy',
            ]);
        });
    }

    public function update(MemberProfile $profile, array $data): MemberProfile
    {
        return DB::transaction(function () use ($profile, $data): MemberProfile {
            $profile = MemberProfile::query()->lockForUpdate()->findOrFail($profile->id);
            abort_if($profile->archived_at !== null, 409, 'Archived member records must be restored before editing.');

            $membershipStatusCode = $data['membership_status'] ?? null;
            unset($data['membership_status']);

            $before = $profile->only([
                'first_name', 'middle_name', 'last_name', 'date_of_birth', 'gender',
                'contact_number', 'email', 'province', 'city_municipality', 'barangay',
                'street_address', 'zip_code', 'family_group_id', 'member_status_id', 'date_joined',
            ]);

            $profile->fill($data);

            if ($membershipStatusCode !== null) {
                $status = MemberStatus::query()->firstOrCreate(
                    ['church_id' => $profile->church_id, 'code' => $membershipStatusCode],
                    ['name' => $membershipStatusCode === 'active' ? 'Active' : 'Unclassified']
                );
                $profile->member_status_id = $status->id;

                if ($membershipStatusCode === 'active') {
                    $profile->date_joined ??= now();
                }
            }

            $profile->save();

            if ($membershipStatusCode === 'active') {
                if ($profile->user) {
                    $account = $profile->user;
                    if ($account->hasRole('Guest', 'web') || ! $account->hasAnyRole(['Member', 'Leader'], 'web')) {
                        $beforeRoles = $account->getRoleNames()->all();
                        if ($account->hasRole('Guest', 'web')) {
                            $account->removeRole('Guest');
                        }
                        $account->assignRole(Role::findOrCreate('Member', 'web'));
                        $account->unsetRelation('roles');
                        AuditTrail::record(
                            'user.role_changed',
                            $account,
                            ['roles' => $beforeRoles],
                            ['roles' => $account->getRoleNames()->all()]
                        );
                    }
                }

                app(AttendanceIdentityService::class)->forMember($profile, 'member_classification');
            }

            if ($profile->user) {
                $profile->user->forceFill([
                    'name' => implode(' ', array_filter([
                        $profile->first_name,
                        $profile->middle_name,
                        $profile->last_name,
                    ])),
                ])->save();
            }

            AuditTrail::record('member.updated', $profile, $before, $profile->only(array_keys($before)));
            return $profile->refresh()->load([
                'user', 'familyGroup', 'membershipStatus',
                'attendanceIdentity.activeCredential', 'attendanceIdentity.latestCredential',
                'archivedBy', 'restoredBy',
            ]);
        });
    }

    public function archive(MemberProfile $profile, string $reason): MemberProfile
    {
        return DB::transaction(function () use ($profile, $reason): MemberProfile {
            $profile = MemberProfile::query()->lockForUpdate()->findOrFail($profile->id);
            abort_if($profile->archived_at !== null, 409, 'Member record is already archived.');
            abort_if($profile->user_id !== null && (int) $profile->user_id === (int) auth()->id(),
                409, 'You cannot deactivate your own account.');

            $account = $profile->user()->lockForUpdate()->first();
            abort_if($account?->hasAnyRole(['Superadmin', 'Developer']) ||
                ($account?->hasRole('Admin') && ! auth()->user()?->hasRole('Superadmin')),
                403, 'You cannot deactivate this administrator account.');

            $profile->forceFill([
                'archived_at' => now(),
                'archived_by' => auth()->id(),
                'archive_reason' => $reason,
            ])->save();

            $account?->tokens()->delete();

            AuditTrail::record('member.archived', $profile, ['archived_at' => null], [
                'archived_at' => $profile->archived_at,
                'reason' => $reason,
            ]);

            return $profile->refresh()->load(['user', 'familyGroup', 'archivedBy', 'restoredBy']);
        });
    }

    public function restore(MemberProfile $profile): MemberProfile
    {
        return DB::transaction(function () use ($profile): MemberProfile {
            $profile = MemberProfile::query()->lockForUpdate()->findOrFail($profile->id);
            abort_if($profile->archived_at === null, 409, 'Member record is not archived.');

            $profile->forceFill([
                'archived_at' => null,
                'archived_by' => null,
                'archive_reason' => null,
                'restored_at' => now(),
                'restored_by' => auth()->id(),
            ])->save();

            AuditTrail::record('member.restored', $profile, ['archived_at' => $profile->getRawOriginal('archived_at')], [
                'archived_at' => null,
                'restored_at' => $profile->restored_at,
            ]);

            return $profile->refresh()->load(['user', 'familyGroup', 'archivedBy', 'restoredBy']);
        });
    }
}
