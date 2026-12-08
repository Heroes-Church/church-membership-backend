<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Church;
use App\Models\RecurringAttendanceSchedule;
use App\Models\VisitorProfile;
use App\Services\AttendanceIdentityService;
use App\Services\AttendanceRecordingService;
use App\Support\AuditTrail;
use App\Support\CurrentChurch;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class PublicAttendanceCheckInController extends Controller
{
    public function show(string $token): JsonResponse
    {
        $session = $this->sessionForToken($token);
        $session->loadMissing('recurringSchedule');
        $church = Church::query()->find($session->church_id);

        return response()->json([
            'session' => [
                'id' => $session->id,
                'title' => $session->title,
                'session_type' => $session->session_type,
                'congregation' => $session->congregation,
                'venue' => $session->venue,
                'service_time' => $session->recurringSchedule?->service_time,
                'primary_color' => $church?->primary_color,
                'service_date' => $session->service_date?->toDateString()
                    ?? $session->started_at?->timezone(config('member-follow-ups.timezone'))->toDateString(),
                'status' => $session->status,
                'is_open' => $session->status === 'open',
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function checkIn(Request $request, string $token): JsonResponse
    {
        $session = $this->sessionForToken($token);
        abort_if($session->status !== 'open', 409, 'This attendance session is closed.');

        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:80', 'not_regex:/^\s*$/'],
            'last_name' => ['required', 'string', 'max:80', 'not_regex:/^\s*$/'],
            'attendance_mode' => ['required', Rule::in(['in_person', 'online'])],
        ]);
        $idempotencyKey = Validator::make(
            ['key' => $request->header('Idempotency-Key')],
            ['key' => ['required', 'uuid']]
        )->validate()['key'];
        $submissionKey = hash('sha256', $idempotencyKey);

        $record = DB::transaction(function () use ($session, $data, $submissionKey): AttendanceRecord {
            $lockedSession = AttendanceSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->firstOrFail();
            abort_if($lockedSession->status !== 'open', 409, 'This attendance session is closed.');

            $existing = AttendanceRecord::query()
                ->where('attendance_session_id', $lockedSession->id)
                ->where('public_submission_key', $submissionKey)
                ->first();
            if ($existing) {
                return $existing;
            }

            $record = AttendanceRecord::query()->create([
                'attendance_session_id' => $lockedSession->id,
                'member_id' => null,
                'attendance_identity_id' => null,
                'checked_in_by' => null,
                'check_in_method' => 'public',
                'checked_in_at' => now(),
                'guest_first_name' => trim($data['first_name']),
                'guest_last_name' => trim($data['last_name']),
                'attendance_mode' => $data['attendance_mode'],
                'public_submission_key' => $submissionKey,
            ]);

            AuditTrail::record(
                'attendance.guest_checked_in',
                $record,
                [],
                [
                    'attendance_session_id' => $lockedSession->id,
                    'attendance_mode' => $data['attendance_mode'],
                ],
                'public_check_in'
            );

            return $record;
        });

        return response()->json([
            'message' => 'You are checked in.',
            'record' => [
                'id' => $record->id,
                'guest_first_name' => $record->guest_first_name,
                'guest_last_name' => $record->guest_last_name,
                'attendance_mode' => $record->attendance_mode,
                'checked_in_at' => $record->checked_in_at,
            ],
        ], $record->wasRecentlyCreated ? 201 : 200)->header('Cache-Control', 'no-store');
    }

    public function selfCheckIn(Request $request, string $token): JsonResponse
    {
        $session = $this->sessionForToken($token);
        abort_if($session->status !== 'open', 409, 'This attendance session is closed.');

        $user = $request->user();
        abort_unless((int) $user->church_id === (int) $session->church_id, 404);
        abort_unless(
            $user->is_active && $user->email_verified_at !== null && $user->activation_pending_at === null,
            403,
            'Your account is not eligible for attendance check-in.'
        );

        $data = $request->validate([
            'attendance_mode' => ['required', Rule::in(['in_person', 'online'])],
        ]);

        $identities = app(AttendanceIdentityService::class);
        $profile = $user->memberProfile;

        if ($profile && $profile->archived_at === null) {
            $identity = $identities->forMember($profile, 'self_check_in');
            $displayName = trim($profile->first_name.' '.$profile->last_name) ?: $user->name;
            $attendeeType = 'member';
        } else {
            $visitor = VisitorProfile::query()->where('user_id', $user->id)->first();
            if ($visitor) {
                abort_if($visitor->archived_at !== null, 409, 'Your visitor record is currently archived.');
            } else {
                $visitor = VisitorProfile::recordRegistration($user, $user->email_verified_at ?? now());
            }
            $identity = $identities->forVisitor($visitor);
            $displayName = $visitor->displayName() ?? $user->name;
            $attendeeType = 'visitor';
        }

        $record = app(AttendanceRecordingService::class)->record(
            $session,
            $identity,
            $user,
            'self',
            null,
            $data['attendance_mode']
        );

        return response()->json([
            'message' => 'You are checked in.',
            'record' => [
                'id' => $record->id,
                'display_name' => $displayName,
                'attendee_type' => $attendeeType,
                'attendance_identity_id' => $record->attendance_identity_id,
                'attendance_mode' => $record->attendance_mode,
                'checked_in_at' => $record->checked_in_at,
            ],
        ], 201)->header('Cache-Control', 'no-store');
    }

    private function sessionForToken(string $token): AttendanceSession
    {
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/', $token) === 1, 404);
        $churchId = app(CurrentChurch::class)->id();
        $tokenHash = hash('sha256', $token);

        $session = AttendanceSession::query()
            ->where('public_checkin_token_hash', $tokenHash)
            ->first();
        if ($session) {
            return $session;
        }

        $schedule = RecurringAttendanceSchedule::query()
            ->where('link_token_hash', $tokenHash)
            ->where('is_active', true)
            ->firstOrFail();
        $localNow = CarbonImmutable::now(config('member-follow-ups.timezone'));
        abort_unless($localNow->dayOfWeek === CarbonImmutable::SUNDAY, 409, 'This recurring check-in is available on Sunday.');
        $serviceDate = $localNow->toDateString();

        return DB::transaction(function () use ($schedule, $churchId, $serviceDate, $localNow): AttendanceSession {
            $lockedSchedule = RecurringAttendanceSchedule::query()
                ->whereKey($schedule->id)
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless($lockedSchedule->is_active, 404);

            $existing = AttendanceSession::query()
                ->where('recurring_schedule_id', $lockedSchedule->id)
                ->whereDate('service_date', $serviceDate)
                ->first();
            if ($existing) {
                return $existing;
            }

            $scheduledStart = $lockedSchedule->service_time
                ? CarbonImmutable::parse(
                    "{$serviceDate} {$lockedSchedule->service_time}",
                    config('member-follow-ups.timezone')
                )->utc()
                : $localNow->utc();
            $session = AttendanceSession::query()->create([
                'church_id' => $churchId,
                'recurring_schedule_id' => $lockedSchedule->id,
                'service_date' => $serviceDate,
                'title' => $lockedSchedule->title,
                'session_type' => 'sunday_service',
                'congregation' => $lockedSchedule->congregation,
                'status' => 'open',
                'started_at' => $scheduledStart,
            ]);

            AuditTrail::record(
                'attendance.recurring_session_opened',
                $session,
                [],
                [
                    'recurring_schedule_id' => $lockedSchedule->id,
                    'service_date' => $serviceDate,
                ],
                'public_check_in'
            );

            return $session;
        });
    }
}
