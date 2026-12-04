<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceCredential;
use App\Models\AttendanceIdentity;
use App\Services\AttendanceCredentialService;
use App\Services\AttendanceIdentityService;
use App\Models\MemberProfile;
use App\Support\CurrentChurch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AttendanceIdentityController extends Controller
{
    public function __construct(
        private readonly AttendanceCredentialService $credentials,
    ) {}

    public function own(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!AttendanceIdentityService::eligibleForOwnId($user)) {
            return $this->uncached(['message' => 'This account is not eligible for a Digital Church ID.'], 403);
        }
        $profile = $user->memberProfile()->first();
        if (!$profile) {
            return $this->uncached(['message' => 'No member profile is associated with this account.'], 404);
        }
        if ($profile->archived_at) {
            return $this->uncached(['message' => 'This account is not eligible for a Digital Church ID.'], 403);
        }

        return $this->readCredential($profile->attendanceIdentity()->first(), $profile);
    }

    public function retrieve(Request $request, AttendanceIdentity $identity): JsonResponse
    {
        abort_unless($request->user()->can('attendance.credentials.issue'), 403);
        abort_unless((int) $identity->church_id === app(CurrentChurch::class)->id(), 404);

        return $this->readCredential($identity, $identity->member);
    }

    public function issue(Request $request, AttendanceIdentity $identity): JsonResponse
    {
        $issued = $this->credentials->issue($identity, $request->user()->id);

        return $this->digitalIdResponse($identity, $identity->member, $issued['credential'], $issued['payload'], 'active');
    }

    public function replace(Request $request, AttendanceIdentity $identity): JsonResponse
    {
        abort_unless($request->user()->can('attendance.credentials.revoke'), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $issued = $this->credentials->replace($identity, $data['reason'], $request->user()->id);

        return $this->digitalIdResponse($identity, $identity->member, $issued['credential'], $issued['payload'], 'active');
    }

    public function revoke(Request $request, AttendanceCredential $credential): JsonResponse
    {
        abort_unless($request->user()->can('attendance.credentials.revoke'), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->credentials->revoke($credential, $data['reason'], $request->user()->id);

        return $this->uncached(['data' => [
            'status' => 'revoked',
            'revoked_at' => $credential->refresh()->revoked_at,
        ]]);
    }

    private function readCredential(?AttendanceIdentity $identity, ?MemberProfile $profile): JsonResponse
    {
        $credential = $identity?->activeCredential()->first();
        if (!$credential) {
            $latest = $identity?->credentials()->orderByDesc('id')->first();
            return $this->digitalIdResponse($identity, $profile, $latest, null, $latest ? 'revoked' : 'not_issued');
        }

        try {
            $payload = $this->credentials->redisplay($credential);
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 409) {
                throw $exception;
            }
            return $this->digitalIdResponse($identity, $profile, $credential, null, 'unavailable');
        }

        return $this->digitalIdResponse($identity, $profile, $credential, $payload, 'active');
    }

    private function digitalIdResponse(?AttendanceIdentity $identity, ?MemberProfile $profile,
        ?AttendanceCredential $credential, ?string $payload, string $status): JsonResponse
    {
        $name = $profile
            ? implode(' ', array_filter([$profile->first_name, $profile->middle_name, $profile->last_name]))
            : $identity?->visitorProfile?->displayName();

        return $this->uncached(['data' => [
            'attendance_reference' => $identity?->public_reference,
            'display_name' => $name,
            'profile_picture' => $profile?->profile_photo,
            'classification' => $profile?->membershipStatus?->name ?? $identity?->visitorProfile?->classification,
            'qr_payload' => $payload,
            'credential_issued_at' => $credential?->issued_at,
            'credential_status' => $status,
        ]]);
    }

    private function uncached(array $data, int $status = 200): JsonResponse
    {
        $response = response()->json($data, $status);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $response->headers->set('Pragma', 'no-cache');
        return $response;
    }
}
