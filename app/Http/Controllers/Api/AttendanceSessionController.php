<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\RecurringAttendanceSchedule;
use App\Models\User;
use App\Models\VisitorProfile;
use App\Services\AttendanceIdentityService;
use App\Services\AttendanceRecordingService;
use App\Support\AuditTrail;
use App\Support\CurrentChurch;
use App\Support\MembershipEnrollmentAccess as Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;

class AttendanceSessionController extends Controller
{
    /**
     * GET /attendance/sessions
     *
     * List attendance sessions.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['open', 'closed'])],
            'q' => ['sometimes', 'string', 'max:100'],
        ]);
        $pattern = isset($filters['q'])
            ? '%'.strtr(mb_strtolower(trim($filters['q'])), ['!' => '!!', '%' => '!%', '_' => '!_']).'%'
            : null;
        $sessions = AttendanceSession::query()
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when($pattern !== null, fn ($query) => $query->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$pattern]))
            ->withCount('records')
            ->latest('id')
            ->paginate(15);
        $recordCounts = AttendanceRecord::query()
            ->select('attendance_session_id')
            ->selectRaw('COUNT(*) AS attendee_count')
            ->groupBy('attendance_session_id');
        $totals = AttendanceSession::query()
            ->leftJoinSub($recordCounts, 'record_counts', function ($join): void {
                $join->on('attendance_sessions.id', '=', 'record_counts.attendance_session_id');
            })
            ->selectRaw('COUNT(*) AS total_sessions, COALESCE(AVG(COALESCE(record_counts.attendee_count, 0)), 0) AS average_attendance')
            ->first();
        $lastSession = AttendanceSession::query()
            ->withCount('records')
            ->latest('started_at')
            ->orderByDesc('id')
            ->first(['id', 'title', 'started_at']);

        return response()->json(array_merge($sessions->toArray(), [
            'summary' => [
                'total_sessions' => (int) $totals->total_sessions,
                'last_session_attendance' => (int) ($lastSession?->records_count ?? 0),
                'average_attendance' => round((float) $totals->average_attendance, 1),
                'recurring_schedules' => RecurringAttendanceSchedule::query()->count(),
            ],
        ]));
    }

    public function eligibleMembers(Request $request, AttendanceSession $attendanceSession): JsonResponse
    {
        abort_unless((int) $request->user()->church_id === (int) $attendanceSession->church_id
            && $request->user()->can('members.view'), 403);
        abort_if($attendanceSession->status !== 'open', 409, 'This attendance session is closed.');
        $search = $request->validate(['q' => ['required', 'string', 'min:2', 'max:80']])['q'];
        $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        $members = User::query()->role('Member')->whereNotNull('email_verified_at')
            ->whereHas('memberProfile', fn ($profile) => $profile->whereNull('archived_at'))
            ->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
            ->orderBy('name')->orderBy('id')->limit(10)->get(['id', 'name']);

        return response()->json(['data' => $members])->header('Cache-Control', 'no-store');
    }

    /**
     * POST /attendance/sessions
     *
     * Create an open attendance session.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'service_id' => ['sometimes', 'integer', Rule::exists('services', 'id')
                ->where('church_id', app(CurrentChurch::class)->id())->where('is_active', true)],
            'session_type' => ['sometimes', Rule::in(['sunday_service', 'event'])],
            'congregation' => [
                Rule::requiredIf(($request->input('session_type') ?? 'sunday_service') === 'sunday_service'),
                'nullable',
                Rule::in(['tagalog', 'english']),
                'prohibited_if:session_type,event',
            ],
            'venue' => [
                Rule::requiredIf($request->input('session_type') === 'event'),
                'nullable',
                'string',
                'max:255',
            ],
            'title' => [
                'required',
                'string',
                'max:150',
            ],
        ]);

        $session = DB::transaction(function () use ($request, $data): AttendanceSession {
            $session = AttendanceSession::query()->create([
                'service_id' => $data['service_id'] ?? null,
                'title' => $data['title'],
                'session_type' => $data['session_type'] ?? 'sunday_service',
                'congregation' => ($data['session_type'] ?? 'sunday_service') === 'sunday_service'
                    ? ($data['congregation'] ?? null)
                    : null,
                'venue' => ($data['session_type'] ?? 'sunday_service') === 'event'
                    ? $data['venue']
                    : null,
                'status' => 'open',
                'started_at' => now(),
                'started_by' => $request->user()->id,
            ]);
            AuditTrail::record('attendance.opened', $session, [], ['status' => 'open']);

            return $session;
        });

        return response()->json([
            'message' => 'Attendance session created.',
            'session' => $session,
        ], 201);
    }

    public function updateType(Request $request, AttendanceSession $attendanceSession): JsonResponse
    {
        $data = $request->validate([
            'session_type' => ['required', Rule::in(['sunday_service', 'event'])],
            'congregation' => [
                Rule::requiredIf($request->input('session_type') === 'sunday_service'),
                'nullable',
                Rule::in(['tagalog', 'english']),
                'prohibited_if:session_type,event',
            ],
            'venue' => [
                Rule::requiredIf($request->input('session_type') === 'event'),
                'nullable',
                'string',
                'max:255',
            ],
        ]);

        $session = DB::transaction(function () use ($attendanceSession, $data): AttendanceSession {
            $session = AttendanceSession::query()
                ->whereKey($attendanceSession->id)
                ->lockForUpdate()
                ->firstOrFail();
            abort_if($session->recurring_schedule_id !== null, 409, 'Recurring sessions inherit their service classification from the schedule.');
            $previousClassification = [
                'session_type' => $session->session_type,
                'congregation' => $session->congregation,
                'venue' => $session->venue,
            ];
            if ($data['session_type'] === 'event') {
                $data['congregation'] = null;
            } else {
                $data['venue'] = null;
            }
            $session->update($data);

            $currentClassification = [
                'session_type' => $session->session_type,
                'congregation' => $session->congregation,
                'venue' => $session->venue,
            ];
            if ($previousClassification !== $currentClassification) {
                AuditTrail::record(
                    'attendance.session_classification_changed',
                    $session,
                    $previousClassification,
                    $currentClassification
                );
            }

            return $session->refresh();
        });

        return response()->json(['message' => 'Attendance session type updated.', 'session' => $session]);
    }

    /**
     * GET /attendance/sessions/{attendanceSession}
     *
     * Show an individual attendance session.
     */
    public function show(
        AttendanceSession $attendanceSession
    ): JsonResponse {
        $attendanceSession->loadCount('records');

        return response()->json([
            'session' => $attendanceSession,
        ]);
    }

    public function publicLink(AttendanceSession $attendanceSession): JsonResponse
    {
        $token = DB::transaction(function () use ($attendanceSession): string {
            $session = AttendanceSession::query()
                ->whereKey($attendanceSession->id)
                ->lockForUpdate()
                ->firstOrFail();
            abort_if($session->status !== 'open', 409, 'Only open attendance sessions can have a public check-in link.');

            if (!$session->public_checkin_token_hash || !$session->encrypted_public_checkin_token) {
                $token = bin2hex(random_bytes(32));
                $session->forceFill([
                    'public_checkin_token_hash' => hash('sha256', $token),
                    'encrypted_public_checkin_token' => Crypt::encryptString($token),
                ])->save();

                return $token;
            }

            return Crypt::decryptString($session->encrypted_public_checkin_token);
        });

        return response()->json([
            'token' => $token,
            'path' => '/c/'.$token,
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * POST /attendance/sessions/{attendanceSession}/check-ins
     *
     * Manually check in one Member.
     */
    public function checkIn(
        Request $request,
        AttendanceSession $attendanceSession
    ): JsonResponse {
        $churchId = app(CurrentChurch::class)->id();

        $data = $request->validate([
            'user_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')
                    ->where('church_id', $churchId),
            ],
        ]);

        $record = DB::transaction(
            function () use (
                $request,
                $attendanceSession,
                $data,
                $churchId
            ): AttendanceRecord {
                // Serialize operations on this session.
                $session = AttendanceSession::query()
                    ->whereKey($attendanceSession->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    (int) $session->church_id === $churchId,
                    404,
                    'Attendance session not found.'
                );

                abort_if(
                    $session->status !== 'open',
                    409,
                    'This attendance session is closed.'
                );

                // Global church scope also applies here.
                $member = User::query()
                    ->whereKey($data['user_id'])
                    ->firstOrFail();

                abort_unless(
                    (int) $member->church_id === $churchId,
                    422,
                    'Member belongs to another church.'
                );

                abort_unless(
                    $member->hasRole('Member'),
                    422,
                    'Only approved Members can be checked in.'
                );

                abort_unless(
                    $member->email_verified_at !== null,
                    422,
                    'Member email must be verified.'
                );

                $profile = $member->memberProfile()->where('church_id', $churchId)->first();

                abort_unless(
                    $profile !== null,
                    422,
                    'Member profile is required.'
                );

                $alreadyCheckedIn = AttendanceRecord::query()
                    ->where(
                        'attendance_session_id',
                        $session->id
                    )
                    ->where('member_id', $profile->id)
                    ->exists();

                abort_if(
                    $alreadyCheckedIn,
                    409,
                    'Member has already checked in.'
                );

                $identity = app(\App\Services\AttendanceIdentityService::class)->forMember($profile);
                $record = app(\App\Services\AttendanceRecordingService::class)->record(
                    $session,
                    $identity,
                    $request->user(),
                    'manual'
                );

                return $record;
            }
        );

        return response()->json([
            'message' => 'Member checked in successfully.',
            'record' => $record,
        ], 201);
    }

    /**
     * GET /attendance/sessions/{attendanceSession}/records
     *
     * List attendance records and basic member details.
     */
    public function records(Request $request, AttendanceSession $attendanceSession): JsonResponse
    {
        $filters = $request->validate(['q' => ['sometimes', 'string', 'max:100']]);
        $searchTokens = isset($filters['q'])
            ? array_filter(preg_split('/\s+/', mb_strtolower(trim($filters['q']))))
            : [];
        $records = $attendanceSession->records()
            ->when($searchTokens !== [], function ($query) use ($searchTokens): void {
                foreach ($searchTokens as $token) {
                    $pattern = '%'.strtr($token, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                    $query->where(function ($matches) use ($pattern): void {
                        $matches->whereRaw("LOWER(guest_first_name) LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("LOWER(guest_last_name) LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereHas('member.user', fn ($user) => $user
                                ->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern]))
                            ->orWhereHas('attendanceIdentity.visitorProfile', fn ($visitor) => $visitor
                                ->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])
                                ->orWhereHas('user', fn ($user) => $user
                                    ->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])));
                    });
                }
            })
            ->with([
                'member.user:id,name,church_id',
                'attendanceIdentity:id,member_id,visitor_profile_id',
                'attendanceIdentity.visitorProfile:id,name,user_id,classification',
                'attendanceIdentity.visitorProfile.user:id,name,church_id',
            ])
            ->latest('checked_in_at')
            ->paginate(25);

        return response()->json([
            'session_id' => $attendanceSession->id,
            'status' => $attendanceSession->status,
            'total_checked_in' => $attendanceSession
                ->records()
                ->count(),
            'records' => $records,
        ]);
    }

    public function destroyRecord(
        AttendanceSession $attendanceSession,
        AttendanceRecord $record
    ): JsonResponse {
        DB::transaction(function () use ($attendanceSession, $record): void {
            $session = AttendanceSession::query()
                ->whereKey($attendanceSession->id)
                ->lockForUpdate()
                ->firstOrFail();
            $lockedRecord = AttendanceRecord::query()
                ->whereKey($record->id)
                ->where('attendance_session_id', $session->id)
                ->lockForUpdate()
                ->firstOrFail();

            AuditTrail::record('attendance.record_removed', $lockedRecord, [
                'attendance_session_id' => $session->id,
                'attendance_mode' => $lockedRecord->attendance_mode,
            ], []);
            $lockedRecord->delete();
        });

        return response()->json(['message' => 'Attendance record removed.']);
    }

    public function checkInVisitor(
        Request $request,
        AttendanceSession $attendanceSession
    ): JsonResponse {
        $actor = $request->user();
        $churchId = app(CurrentChurch::class)->id();
        abort_unless((int) $actor->church_id === $churchId, 403);
        abort_if($attendanceSession->status !== 'open', 409, 'This attendance session is closed.');

        $data = $request->validate([
            'visitor_profile_id' => [
                'nullable',
                'integer',
                Rule::exists('visitor_profiles', 'id')->where('church_id', $churchId),
            ],
            'name' => ['required_without:visitor_profile_id', 'nullable', 'string', 'max:160'],
            'contact_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'contact_number' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[0-9+(). -]+$/D'],
            'attendance_mode' => ['sometimes', Rule::in(['in_person', 'online'])],
        ]);

        if (! empty($data['visitor_profile_id'])) {
            $visitor = VisitorProfile::query()->findOrFail($data['visitor_profile_id']);
            abort_if($visitor->archived_at !== null, 409, 'Archived visitors cannot be checked in.');
        } else {
            abort_unless(
                $actor->can('attendance.visitors.register') || $actor->can(Access::VISITOR_CREATE),
                403,
                'You do not have permission to register a new visitor.'
            );
            $visitor = VisitorProfile::query()->create([
                'name' => trim($data['name']),
                'contact_email' => isset($data['contact_email']) ? strtolower(trim($data['contact_email'])) : null,
                'contact_number' => isset($data['contact_number']) ? trim($data['contact_number']) : null,
                'classification' => 'undetermined',
                'registered_by' => $actor->id,
                'registered_at' => now(),
            ]);
            AuditTrail::record('visitor.registered', $visitor, [], [
                'visitor_profile_id' => $visitor->id,
                'source' => 'attendance_check_in',
            ]);
        }

        $identity = app(AttendanceIdentityService::class)->forVisitor($visitor);
        $record = app(AttendanceRecordingService::class)->record(
            $attendanceSession,
            $identity,
            $actor,
            'manual',
            null,
            $data['attendance_mode'] ?? 'in_person'
        );

        return response()->json([
            'message' => 'Visitor checked in successfully.',
            'record' => [
                'id' => $record->id,
                'visitor_profile_id' => $visitor->id,
                'display_name' => $visitor->displayName(),
                'attendance_identity_id' => $record->attendance_identity_id,
                'attendance_mode' => $record->attendance_mode,
                'checked_in_at' => $record->checked_in_at,
            ],
        ], 201);
    }

    public function linkRecordToVisitor(
        Request $request,
        AttendanceSession $attendanceSession,
        AttendanceRecord $record
    ): JsonResponse {
        $actor = $request->user();
        $churchId = app(CurrentChurch::class)->id();
        abort_unless((int) $actor->church_id === $churchId, 403);

        $data = $request->validate([
            'visitor_profile_id' => [
                'nullable',
                'integer',
                Rule::exists('visitor_profiles', 'id')->where('church_id', $churchId),
            ],
            'create_visitor' => ['sometimes', 'boolean'],
        ]);

        if (empty($data['visitor_profile_id']) && ! $request->boolean('create_visitor')) {
            abort(422, 'Select an existing visitor or choose to create a new visitor profile.');
        }

        $updated = DB::transaction(function () use ($actor, $attendanceSession, $record, $data, $request): array {
            $lockedSession = AttendanceSession::query()->lockForUpdate()->findOrFail($attendanceSession->id);
            $lockedRecord = AttendanceRecord::query()
                ->whereKey($record->id)
                ->where('attendance_session_id', $lockedSession->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_if(
                $lockedRecord->member_id !== null || $lockedRecord->attendance_identity_id !== null,
                409,
                'This attendance record is already linked to a profile.'
            );

            if (! empty($data['visitor_profile_id'])) {
                $visitor = VisitorProfile::query()->lockForUpdate()->findOrFail($data['visitor_profile_id']);
                abort_if($visitor->archived_at !== null, 409, 'Archived visitors cannot be linked to attendance records.');
            } else {
                abort_unless(
                    $actor->can('attendance.visitors.register') || $actor->can(Access::VISITOR_CREATE),
                    403,
                    'You do not have permission to register a new visitor.'
                );
                $fullName = trim(implode(' ', array_filter([
                    $lockedRecord->guest_first_name,
                    $lockedRecord->guest_last_name,
                ])));
                abort_if($fullName === '', 422, 'This attendance record does not contain a guest name.');

                $visitor = VisitorProfile::query()->create([
                    'name' => $fullName,
                    'classification' => 'undetermined',
                    'registered_by' => $actor->id,
                    'registered_at' => $lockedRecord->checked_in_at ?? now(),
                ]);
                AuditTrail::record('visitor.registered', $visitor, [], [
                    'visitor_profile_id' => $visitor->id,
                    'source' => 'attendance_reconciliation',
                ]);
            }

            $identity = app(AttendanceIdentityService::class)->forVisitor($visitor);

            $duplicate = AttendanceRecord::query()
                ->where('attendance_session_id', $lockedSession->id)
                ->whereKeyNot($lockedRecord->id)
                ->where(function ($query) use ($identity): void {
                    $query->where('attendance_identity_id', $identity->id);
                    if ($identity->member_id !== null) {
                        $query->orWhere('member_id', $identity->member_id);
                    }
                })
                ->exists();
            abort_if($duplicate, 409, 'This visitor already has an attendance record in this session.');

            $lockedRecord->attendance_identity_id = $identity->id;
            if ($identity->member_id !== null) {
                $lockedRecord->member_id = $identity->member_id;
            }
            if ($lockedRecord->checked_in_by === null) {
                $lockedRecord->checked_in_by = $actor->id;
            }
            $lockedRecord->save();

            AuditTrail::record('attendance.record_linked_to_visitor', $lockedRecord, [
                'attendance_identity_id' => null,
            ], [
                'attendance_identity_id' => $identity->id,
                'visitor_profile_id' => $visitor->id,
            ]);

            return [
                'record_id' => $lockedRecord->id,
                'visitor_profile_id' => $visitor->id,
                'display_name' => $visitor->displayName(),
                'attendance_identity_id' => $identity->id,
            ];
        });

        return response()->json([
            'message' => 'Attendance record linked to visitor profile.',
            'data' => $updated,
        ]);
    }

    /**
     * PATCH /attendance/sessions/{attendanceSession}/close
     *
     * Close a session and reject future check-ins.
     */
    public function close(
        Request $request,
        AttendanceSession $attendanceSession
    ): JsonResponse {
        $session = DB::transaction(
            function () use (
                $request,
                $attendanceSession
            ): AttendanceSession {
                $session = AttendanceSession::query()
                    ->whereKey($attendanceSession->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_if(
                    $session->status !== 'open',
                    409,
                    'Attendance session is already closed.'
                );

                $session->update([
                    'status' => 'closed',
                    'ended_at' => now(),
                    'ended_by' => $request->user()->id,
                ]);

                AuditTrail::record('attendance.closed', $session, ['status' => 'open'], ['status' => 'closed']);

                return $session->refresh();
            }
        );

        return response()->json([
            'message' => 'Attendance session closed.',
            'session' => $session,
        ]);
    }

    public function destroy(AttendanceSession $attendanceSession): JsonResponse
    {
        DB::transaction(function () use ($attendanceSession): void {
            $session = AttendanceSession::query()
                ->whereKey($attendanceSession->id)
                ->lockForUpdate()
                ->firstOrFail();
            abort_if($session->recurring_schedule_id !== null, 409, 'Recurring service sessions cannot be deleted.');
            abort_if($session->records()->exists(), 409, 'Sessions with attendance records cannot be deleted.');

            AuditTrail::record('attendance.session_deleted', $session, [
                'title' => $session->title,
                'status' => $session->status,
            ], []);
            $session->delete();
        });

        return response()->json(['message' => 'Attendance session deleted.']);
    }
}
