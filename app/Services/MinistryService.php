<?php

namespace App\Services;

use App\Models\MemberProfile;
use App\Models\Ministry;
use App\Models\MinistryInterest;
use App\Models\MinistryMember;
use App\Support\AuditTrail;
use App\Support\MinistryAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MinistryService
{
    public function saveMinistry(?int $id, array $data, bool $status = false): Ministry
    {
        try {
            return DB::transaction(function () use ($id, $data, $status): Ministry {
                $ministry = $id === null ? new Ministry : $this->lockedMinistry($id);
                $event = $status ? ($data['is_active'] ? 'activated' : 'deactivated') : 'updated';
                $this->save($ministry, $data, 'ministry.'.($id === null ? 'created' : $event));
                return $ministry;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'A ministry with this name already exists in this church.']);
        }
    }

    public function assign(int $id, array $data): MinistryMember
    {
        try {
            return DB::transaction(function () use ($id, $data): MinistryMember {
                $ministry = $this->lockedMinistry($id);
                $this->requireActive($ministry);
                $this->requireEligibleProfile($data['member_id']);
                abort_if($ministry->participations()->active()->where('member_id', $data['member_id'])->exists(),
                    409, 'This member already has an active assignment in this ministry.');
                $this->validateJoinDate($ministry, $data['member_id'], $data['joined_at']);
                $assignment = $ministry->participations()->make();
                $this->save($assignment, $data, 'ministry.participant_assigned');
                return $assignment;
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'This member already has an active assignment in this ministry.');
        }
    }

    public function editAssignment(int $id, int $assignmentId, array $data, bool $ending = false): MinistryMember
    {
        return DB::transaction(function () use ($id, $assignmentId, $data, $ending): MinistryMember {
            $ministry = $this->lockedMinistry($id);
            $assignment = $ministry->participations()->lockForUpdate()->findOrFail($assignmentId);
            if ($ending && $assignment->left_at) {
                return $assignment;
            }
            abort_if($assignment->left_at, 409, 'Ended assignments are read-only.');
            if ($ending) {
                $data = ['left_at' => today()->toDateString()];
                abort_if($assignment->joined_at?->isFuture(), 409, 'The assignment cannot end before its join date.');
            } else {
                $this->requireActive($ministry);
                if (isset($data['joined_at'])) {
                    $this->validateJoinDate($ministry, $assignment->member_id, $data['joined_at']);
                }
            }
            $this->save($assignment, $data, $ending ? 'ministry.participant_ended' : 'ministry.participation_updated');
            return $assignment;
        });
    }

    public function saveInterest(int $id, ?int $interestId, array $data): MinistryInterest
    {
        try {
            return DB::transaction(function () use ($id, $interestId, $data): MinistryInterest {
                $ministry = $this->lockedMinistry($id);
                if ($interestId === null) {
                    $this->requireActive($ministry);
                    $this->requireEligibleProfile($data['member_id']);
                    $interest = $ministry->interests()->make();
                } else {
                    $interest = $ministry->interests()->lockForUpdate()->findOrFail($interestId);
                    $this->requireActive($ministry);
                    abort_if($interest->status !== 'pending' && $interest->status !== $data['status'],
                        409, 'This interest already has an outcome. Reopening or changing the outcome is unavailable.');
                }
                $this->save($interest, $data, $interestId === null ? 'ministry.interest_created' : 'ministry.interest_status_changed');
                return $interest;
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'This member already has an interest record for this ministry.');
        }
    }

    private function lockedMinistry(int $id): Ministry
    {
        return Ministry::query()->lockForUpdate()->findOrFail($id);
    }

    private function requireActive(Ministry $ministry): void
    {
        abort_unless($ministry->is_active, 409, 'This ministry is inactive.');
    }

    private function requireEligibleProfile(int $id): void
    {
        $member = MemberProfile::query()->lockForUpdate()->findOrFail($id);
        $account = $member->user_id === null ? null : $member->user()->lockForUpdate()->first();
        if ($member->archived_at || ($member->user_id !== null && (!$account || !MinistryAccess::eligible($account)))) {
            throw ValidationException::withMessages(['member_id' => 'Select a non-archived profile. Linked accounts must be active, verified, activated and not classified as Guest.']);
        }
    }

    private function validateJoinDate(Ministry $ministry, int $memberId, string $date): void
    {
        $lastExit = $ministry->participations()->inactive()->where('member_id', $memberId)->max('left_at');
        if ($lastExit && $date < substr($lastExit, 0, 10)) {
            throw ValidationException::withMessages(['joined_at' => 'The rejoin date cannot precede the last end date.']);
        }
    }

    private function save(Model $record, array $data, string $event): void
    {
        $record->fill($data);
        if ($record->exists && !$record->isDirty()) {
            return;
        }

        $fields = array_keys($data);
        $before = $record->exists ? array_intersect_key($record->getRawOriginal(), $data) : [];
        $record->save();
        $after = array_intersect_key($record->getAttributes(), array_flip([...$fields, 'ministry_id', 'member_id', 'status']));
        AuditTrail::record($event, $record, $before, $after);
    }
}
