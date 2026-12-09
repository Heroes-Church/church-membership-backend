<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceCredential;
use App\Models\AttendanceIdentity;
use App\Models\MemberProfile;
use App\Models\MinistryRoleAssignment;
use App\Services\AttendanceCredentialService;
use App\Services\AttendanceIdentityService;
use App\Support\CurrentChurch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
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

    public function batch(Request $request, AttendanceIdentityService $identities): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['issue', 'replace', 'revoke'])],
            'member_ids' => ['required', 'array', 'min:1', 'max:100'],
            'member_ids.*' => ['required', 'integer', 'distinct'],
            'reason' => ['required_if:action,replace,revoke', 'nullable', 'string', 'max:255'],
        ]);

        $action = $data['action'];
        $user = $request->user();

        if ($action === 'issue' || $action === 'replace') {
            abort_unless($user->can('attendance.credentials.issue'), 403);
        }
        if ($action === 'replace' || $action === 'revoke') {
            abort_unless($user->can('attendance.credentials.revoke'), 403);
        }

        $churchId = app(CurrentChurch::class)->id();
        $members = MemberProfile::query()
            ->where('church_id', $churchId)
            ->whereIn('id', $data['member_ids'])
            ->with(['attendanceIdentity.activeCredential', 'attendanceIdentity.latestCredential'])
            ->get()
            ->keyBy('id');

        $succeeded = 0;
        $skipped = 0;
        $failed = 0;
        $errors = [];

        foreach ($data['member_ids'] as $memberId) {
            $member = $members->get($memberId);
            if (! $member) {
                $failed++;
                $errors[] = ['member_id' => $memberId, 'message' => 'Member record not found in this church.'];
                continue;
            }
            if ($member->archived_at !== null) {
                $failed++;
                $errors[] = ['member_id' => $memberId, 'message' => 'Archived member records cannot be modified.'];
                continue;
            }

            try {
                if ($action === 'issue') {
                    $identity = $member->attendanceIdentity ?? $identities->forMember($member, 'batch_issue');
                    if ($identity->activeCredential()->exists()) {
                        $skipped++;
                        continue;
                    }
                    $this->credentials->issue($identity, $user->id);
                    $succeeded++;
                } elseif ($action === 'replace') {
                    $identity = $member->attendanceIdentity;
                    if (! $identity) {
                        $failed++;
                        $errors[] = ['member_id' => $memberId, 'message' => 'No Digital ID credential exists to replace.'];
                        continue;
                    }
                    $this->credentials->replace($identity, trim((string) $data['reason']), $user->id);
                    $succeeded++;
                } else {
                    $activeCredential = $member->attendanceIdentity?->activeCredential;
                    if (! $activeCredential) {
                        $skipped++;
                        continue;
                    }
                    $this->credentials->revoke($activeCredential, trim((string) $data['reason']), $user->id);
                    $succeeded++;
                }
            } catch (HttpExceptionInterface $exception) {
                $failed++;
                $errors[] = ['member_id' => $memberId, 'message' => $exception->getMessage() ?: 'Operation failed.'];
            }
        }

        return $this->uncached(['data' => [
            'action' => $action,
            'total' => count($data['member_ids']),
            'succeeded' => $succeeded,
            'skipped' => $skipped,
            'failed' => $failed,
            'errors' => $errors,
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
            'classification' => $this->resolveDisplayRole($identity, $profile),
            'qr_payload' => $payload,
            'credential_issued_at' => $credential?->issued_at,
            'credential_status' => $status,
        ]]);
    }

    private function resolveDisplayRole(?AttendanceIdentity $identity, ?MemberProfile $profile): ?string
    {
        if (! $profile) {
            return $identity?->visitorProfile?->classification;
        }

        $ministryNames = collect();
        $user = $profile->user;

        if ($user) {
            $scopedNames = MinistryRoleAssignment::query()
                ->where('church_id', $profile->church_id)
                ->where('user_id', $user->id)
                ->with('ministry:id,name')
                ->get()
                ->pluck('ministry.name')
                ->filter();
            $ministryNames = $ministryNames->merge($scopedNames);
        }

        $memberLeaderMinistries = $profile->ministryParticipations()
            ->whereNull('left_at')
            ->whereRaw('LOWER(role) = ?', ['leader'])
            ->with('ministry:id,name')
            ->get()
            ->pluck('ministry.name')
            ->filter();
        $ministryNames = $ministryNames->merge($memberLeaderMinistries)->unique()->values();

        if ($ministryNames->isNotEmpty()) {
            return 'Leader — '.$ministryNames->join(', ');
        }

        if ($user?->hasAnyRole(['Superadmin', 'Admin'], 'web')) {
            return 'Admin';
        }

        if ($user?->hasRole('Leader', 'web')) {
            return 'Leader';
        }

        if ($user?->hasRole('Member', 'web')) {
            return 'Member';
        }

        return $profile->membershipStatus?->code === 'active'
            ? 'Member'
            : ($profile->membershipStatus?->name ?? 'Member');
    }

    private function uncached(array $data, int $status = 200): JsonResponse
    {
        $response = response()->json($data, $status);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $response->headers->set('Pragma', 'no-cache');
        return $response;
    }
}
