<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceIdentity;
use App\Models\AttendanceSession;
use App\Services\AttendanceCredentialService;
use App\Services\AttendanceRecordingService;
use App\Support\CurrentChurch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class AttendanceQrController extends Controller
{
    public function __construct(
        private readonly AttendanceCredentialService $credentials,
        private readonly AttendanceRecordingService $attendance,
    ) {}

    public function resolve(Request $request, AttendanceSession $attendanceSession): JsonResponse
    {
        abort_unless($request->user()->can('attendance.check-in.record'), 403);
        abort_unless((int) $request->user()->church_id === (int) $attendanceSession->church_id, 403);
        abort_unless((int) $attendanceSession->church_id === app(CurrentChurch::class)->id(), 404);
        abort_if($attendanceSession->status !== 'open', 409, 'This attendance session is closed.');

        $payload = $request->validate(['qr_payload' => ['required', 'string', 'max:80']])['qr_payload'];
        $credential = $this->credentials->validate($payload);
        $identity = AttendanceIdentity::query()->findOrFail($credential->attendance_identity_id);
        abort_unless((int) $identity->church_id === app(CurrentChurch::class)->id(), 404);

        $confirmation = bin2hex(random_bytes(32));
        Cache::put('attendance-confirm:'.$confirmation, [
            'church_id' => app(CurrentChurch::class)->id(),
            'staff_id' => $request->user()->id,
            'session_id' => $attendanceSession->id,
            'identity_id' => $identity->id,
            'credential_id' => $credential->id,
        ], now()->addMinutes(2));

        $name = $identity->member
            ? trim($identity->member->first_name.' '.($identity->member->middle_name ? $identity->member->middle_name.' ' : '').$identity->member->last_name)
            : ($identity->visitorProfile?->displayName() ?? 'Guest');

        $response = response()->json(['data' => [
            'confirmation_reference' => $confirmation,
            'attendance_reference' => $identity->public_reference,
            'display_name' => $name,
            'classification' => $identity->member?->membershipStatus?->name
                ?? $identity->visitorProfile?->classification
                ?? 'Visitor',
            'session_status' => $attendanceSession->status,
        ]]);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        return $response;
    }

    public function confirm(Request $request, AttendanceSession $attendanceSession): JsonResponse
    {
        abort_unless($request->user()->can('attendance.check-in.record'), 403);
        abort_unless((int) $request->user()->church_id === (int) $attendanceSession->church_id, 403);
        $reference = $request->validate(['confirmation_reference' => ['required', 'string', 'size:64']])['confirmation_reference'];
        $bound = Cache::pull('attendance-confirm:'.$reference);

        abort_unless(is_array($bound), 422, 'The attendance confirmation reference is invalid or expired.');
        abort_unless((int) $bound['church_id'] === app(CurrentChurch::class)->id(), 422, 'Invalid attendance confirmation reference.');
        abort_unless((int) $bound['staff_id'] === (int) $request->user()->id, 422, 'Invalid attendance confirmation reference.');
        abort_unless((int) $bound['session_id'] === (int) $attendanceSession->id, 422, 'Invalid attendance confirmation reference.');

        $identity = AttendanceIdentity::query()->findOrFail($bound['identity_id']);
        $credential = \App\Models\AttendanceCredential::query()->findOrFail($bound['credential_id']);
        abort_unless((int) $credential->church_id === app(CurrentChurch::class)->id(), 422, 'Invalid attendance credential.');
        abort_if($credential->revoked_at !== null, 410, 'Attendance credential has been revoked.');

        $lockedSession = AttendanceSession::query()->lockForUpdate()->findOrFail($attendanceSession->id);
        abort_if($lockedSession->status !== 'open', 409, 'This attendance session is closed.');

        $record = $this->attendance->record($lockedSession, $identity, $request->user(), 'qr', $reference);

        $response = response()->json([
            'data' => [
                'attendance_record_id' => $record->id,
                'attendance_identity_id' => $record->attendance_identity_id,
                'check_in_method' => 'qr',
                'checked_in_at' => $record->checked_in_at,
            ],
        ], 201);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        return $response;
    }
}
