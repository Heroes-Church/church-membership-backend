<?php

namespace App\Services;

use App\Models\AttendanceIdentity;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\CurrentChurch;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class AttendanceRecordingService
{
    public function record(
        AttendanceSession $session,
        AttendanceIdentity $identity,
        User $actor,
        string $method,
        ?string $confirmationReference = null,
        string $attendanceMode = 'in_person'
    ): AttendanceRecord {
        $churchId = app(CurrentChurch::class)->id();

        abort_unless((int) $session->church_id === $churchId, 404, 'Attendance session not found.');
        abort_unless((int) $identity->church_id === $churchId, 422, 'Attendance identity belongs to another church.');
        abort_unless((int) $actor->church_id === $churchId, 403, 'Recording personnel belong to another church.');

        try {
            return DB::transaction(function () use ($session, $identity, $actor, $method, $confirmationReference, $attendanceMode, $churchId): AttendanceRecord {
                $lockedSession = AttendanceSession::query()->lockForUpdate()->findOrFail($session->id);
                abort_unless((int) $lockedSession->church_id === $churchId, 404, 'Attendance session not found.');
                abort_if($lockedSession->status !== 'open', 409, 'This attendance session is closed.');

                $lockedIdentity = AttendanceIdentity::query()->lockForUpdate()->findOrFail($identity->id);
                abort_unless((int) $lockedIdentity->church_id === $churchId, 422, 'Attendance identity belongs to another church.');

                $record = AttendanceRecord::query()->where('attendance_session_id', $lockedSession->id)
                    ->where(function ($query) use ($lockedIdentity): void {
                        $query->where('attendance_identity_id', $lockedIdentity->id);
                        if ($lockedIdentity->member_id !== null) {
                            $query->orWhere('member_id', $lockedIdentity->member_id);
                        }
                    })->lockForUpdate()->first();
                if ($record) {
                    abort(409, 'This attendee has already been recorded for this session.');
                }

                $record = new AttendanceRecord([
                    'attendance_session_id' => $lockedSession->id,
                    'attendance_identity_id' => $lockedIdentity->id,
                    'member_id' => $lockedIdentity->member_id,
                    'checked_in_by' => $actor->id,
                    'check_in_method' => $method,
                    'attendance_mode' => $attendanceMode,
                    'checked_in_at' => now(),
                ]);
                $record->save();

                AuditTrail::record('attendance.checked_in', $record, [], [
                    'attendance_session_id' => $lockedSession->id,
                    'attendance_identity_id' => $lockedIdentity->id,
                    'check_in_method' => $method,
                ]);

                return $record;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'This attendee has already been recorded for this session.');
        }
    }
}
