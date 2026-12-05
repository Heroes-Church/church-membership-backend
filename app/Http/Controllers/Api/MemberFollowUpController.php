<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceMonitoringPeriod;
use App\Models\MemberFollowUp;
use App\Models\MemberFollowUpDeferral;
use App\Models\MemberProfile;
use App\Models\User;
use App\Services\MemberAttendanceMonitoring;
use App\Support\AuditTrail;
use App\Support\FollowUpAccess as Access;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MemberFollowUpController extends Controller
{
    private const OUTCOMES = ['membership_retained', 'needs_further_follow_up', 'referred_for_membership_review', 'unable_to_contact'];
    private const ATTEMPT_OUTCOMES = ['contacted', 'no_response', 'requested_callback', 'invalid_contact'];
    private const DATE_TIME = ['date_format:Y-m-d\TH:i:sP'];

    public function summary(Request $request, int $member, MemberAttendanceMonitoring $monitoring): JsonResponse
    {
        $this->authorizeMember($request, Access::VIEW_STATUS);
        $profile = $monitoring->enrich(MemberProfile::query())->findOrFail($member);

        return response()->json(['data' => $monitoring->summary($profile)]);
    }

    public function index(Request $request): JsonResponse
    {
        $query = Access::cases(MemberFollowUp::query(), $request->user());
        $filters = $request->validate([
            'member_id' => ['sometimes', 'integer', 'min:1'],
            'queue' => ['sometimes', Rule::in(['open', 'first_contact'])],
            'assigned_to' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', Rule::in([...MemberFollowUp::OPEN_STATUSES, 'resolved'])],
            'outcome' => ['sometimes', Rule::in(self::OUTCOMES)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        if (isset($filters['queue'])) {
            $query->whereNull('resolved_at')->with('member:id,first_name,last_name');
            if ($filters['queue'] === 'first_contact') {
                $query->doesntHave('attempts');
            }
        }
        foreach (Arr::except($filters, ['page', 'queue']) as $column => $value) {
            $query->where($column, $value);
        }

        return $this->paginated($query->latest('id')->paginate(15)->withQueryString());
    }

    public function show(Request $request, int $case): JsonResponse
    {
        $record = Access::cases(MemberFollowUp::query(), $request->user())->findOrFail($case);
        return response()->json(['data' => $record]);
    }

    public function attempts(Request $request, int $case): JsonResponse
    {
        abort_unless($request->user()->can(Access::VIEW_DETAILS), 403);
        $record = Access::cases(MemberFollowUp::query(), $request->user())->findOrFail($case);

        return $this->paginated($record->attempts()->latest('attempted_at')->latest('id')->paginate(15));
    }

    public function store(Request $request, int $member, MemberAttendanceMonitoring $monitoring): JsonResponse
    {
        $this->authorizeMember($request, Access::MANAGE_ALL);
        abort_unless($request->user()->can(Access::VIEW_DETAILS), 403);
        $data = $this->assignmentData($request, false);

        try {
            $record = DB::transaction(function () use ($request, $member, $monitoring, $data) {
                MemberProfile::query()->lockForUpdate()->findOrFail($member);
                $profile = $monitoring->enrich(MemberProfile::query())->findOrFail($member);
                $summary = $monitoring->summary($profile);
                abort_unless($summary['may_start_follow_up'], 409, 'This member is not eligible for a new follow-up case.');

                $case = MemberFollowUp::query()->create([
                    ...$data,
                    'member_id' => $member,
                    'created_by' => $request->user()->id,
                    'triggered_at' => now(),
                    'last_attended_at' => CarbonImmutable::parse($summary['last_verified_attendance_at'])->utc(),
                    'window_starts_on' => $summary['window_starts_on'],
                    'window_ends_before' => $summary['window_ends_before'],
                    'status' => 'pending',
                ]);
                AuditTrail::record('member_follow_up.created', $case, [],
                    Arr::only($case->getAttributes(), ['member_id', 'status', 'assigned_to', 'due_at']));

                return $case;
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'A follow-up case has already been recorded for this member or attendance episode.');
        }

        return response()->json(['data' => $record], 201);
    }

    public function assign(Request $request, int $case): JsonResponse
    {
        abort_unless($request->user()->can(Access::MANAGE_ALL), 403);
        return $this->mutate($request, $case, function (MemberFollowUp $record) use ($request) {
            $data = $this->assignmentData($request, true);
            $this->updateCase($record, 'assigned', $data);

            return $record;
        });
    }

    public function recordAttempt(Request $request, int $case): JsonResponse
    {
        return $this->mutate($request, $case, function (MemberFollowUp $record) use ($request) {
            $data = $request->validate([
                'contact_method' => ['required', Rule::in(['phone', 'text', 'email', 'in_person', 'other'])],
                'attempted_at' => ['required', ...self::DATE_TIME],
                'outcome' => ['required', Rule::in(self::ATTEMPT_OUTCOMES)],
                'notes' => ['nullable', 'string', 'max:500'],
            ]);
            $data['attempted_at'] = CarbonImmutable::parse($data['attempted_at'])->utc();
            if ($data['attempted_at']->greaterThan(now())) {
                throw ValidationException::withMessages(['attempted_at' => 'The attempt cannot be in the future.']);
            }

            $attempt = $record->attempts()->create([...$data, 'contacted_by' => $request->user()->id]);
            AuditTrail::record('member_follow_up.attempt_recorded', $attempt, [],
                Arr::only($attempt->getAttributes(), ['member_follow_up_id', 'contact_method', 'attempted_at', 'outcome']));

            return $attempt;
        }, 201);
    }

    public function status(Request $request, int $case): JsonResponse
    {
        return $this->mutate($request, $case, function (MemberFollowUp $record) use ($request) {
            $data = $request->validate([
                'status' => ['required', Rule::in(['in_progress', 'contacted', 'unable_to_contact'])],
                'outcome' => ['sometimes', 'nullable', 'prohibited_unless:status,in_progress', Rule::in(['needs_further_follow_up'])],
            ]);
            $outcomes = match ($data['status']) {
                'contacted' => ['contacted', 'requested_callback'],
                'unable_to_contact' => ['no_response', 'invalid_contact'],
                default => [],
            };
            abort_if($outcomes && !$record->attempts()->whereIn('outcome', $outcomes)->exists(),
                409, 'Record a matching contact attempt first.');
            $this->updateCase($record, 'status_changed', $data);

            return $record;
        });
    }

    public function refer(Request $request, int $case): JsonResponse
    {
        return $this->mutate($request, $case, function (MemberFollowUp $record) use ($request) {
            abort_if($record->referred_at !== null, 409, 'This case has already been referred.');
            $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

            $this->updateCase($record, 'referred', [
                'referred_at' => now(),
                'referred_by' => $request->user()->id,
                'referral_reason' => $data['reason'],
            ]);

            return $record;
        });
    }

    public function resolve(Request $request, int $case): JsonResponse
    {
        return $this->mutate($request, $case, function (MemberFollowUp $record) use ($request) {
            $data = $request->validate([
                'outcome' => ['required', Rule::in(array_diff(self::OUTCOMES, ['needs_further_follow_up']))],
            ]);
            $documented = match ($data['outcome']) {
                'membership_retained' => $record->attempts()->whereIn('outcome', ['contacted', 'requested_callback'])->exists(),
                'unable_to_contact' => $record->attempts()->whereIn('outcome', ['no_response', 'invalid_contact'])->exists(),
                'referred_for_membership_review' => $record->referred_at !== null,
                default => false,
            };
            abort_unless($documented, 409, 'Record the documented outcome or referral before resolving.');
            $this->updateCase($record, 'resolved', [
                ...$data,
                'status' => 'resolved',
                'resolved_at' => now(),
                'resolved_by' => $request->user()->id,
            ]);

            return $record;
        });
    }

    public function coverageIndex(Request $request): JsonResponse
    {
        Access::assertChurch($request->user());
        abort_unless($request->user()->can(Access::MANAGE_COVERAGE), 403);
        return $this->paginated(AttendanceMonitoringPeriod::query()->latest('id')->paginate(15));
    }

    public function certifyCoverage(Request $request, MemberAttendanceMonitoring $monitoring): JsonResponse
    {
        Access::assertChurch($request->user());
        abort_unless($request->user()->can(Access::MANAGE_COVERAGE), 403);

        $data = $request->validate([
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_before' => ['required', 'date_format:Y-m-d', 'after:starts_on', 'before_or_equal:'.$monitoring->localNow->toDateString()],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $period = DB::transaction(function () use ($request, $data) {
                $period = AttendanceMonitoringPeriod::query()->create([...$data, 'certified_by' => $request->user()->id]);
                AuditTrail::record('attendance.coverage_certified', $period, [], $period->only(['starts_on', 'ends_before']));

                return $period;
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'This coverage period has already been certified.');
        }

        return response()->json(['data' => $period], 201);
    }

    public function deferrals(Request $request, int $member): JsonResponse
    {
        $this->authorizeMember($request, Access::MANAGE_ALL);
        abort_unless($request->user()->can(Access::VIEW_DETAILS), 403);
        MemberProfile::query()->findOrFail($member);

        return $this->paginated(MemberFollowUpDeferral::query()->where('member_id', $member)->latest('id')->paginate(15));
    }

    public function defer(Request $request, int $member, MemberAttendanceMonitoring $monitoring): JsonResponse
    {
        $this->authorizeMember($request, Access::MANAGE_ALL);
        abort_unless($request->user()->can(Access::VIEW_DETAILS), 403);
        $data = $request->validate([
            'kind' => ['required', Rule::in(['exemption', 'deferral'])],
            'reason' => ['required', 'string', 'max:500'],
            'review_on' => ['required', 'date_format:Y-m-d', 'after:'.$monitoring->localNow->toDateString()],
        ]);
        $record = DB::transaction(function () use ($request, $member, $data) {
            $profile = MemberProfile::query()->lockForUpdate()->findOrFail($member);
            abort_if($profile->archived_at !== null, 409, 'This member is archived.');

            $record = MemberFollowUpDeferral::query()->create([
                ...$data,
                'member_id' => $member,
                'recorded_by' => $request->user()->id,
            ]);
            AuditTrail::record('member_follow_up.deferred', $record, [], $record->only(['member_id', 'kind', 'review_on']));

            return $record;
        });

        return response()->json(['data' => $record], 201);
    }

    private function authorizeMember(Request $request, string $permission): void
    {
        Access::assertChurch($request->user());
        abort_unless(Access::canViewMembers($request->user()) && $request->user()->can($permission), 403);
    }

    private function assignmentData(Request $request, bool $required): array
    {
        $data = $request->validate([
            'assigned_to' => [$required ? 'present' : 'sometimes', 'nullable', 'integer', 'min:1'],
            'due_at' => ['sometimes', 'nullable', ...self::DATE_TIME],
        ]);
        if (isset($data['assigned_to'])) {
            $account = User::query()->whereDoesntHave('memberProfile', fn ($query) => $query->whereNotNull('archived_at'))
                ->where('is_active', true)->find($data['assigned_to']);
            if (!$account || !$account->can(Access::VIEW_DETAILS) ||
                (!$account->can(Access::MANAGE_ASSIGNED) && !$account->can(Access::MANAGE_ALL))) {
                throw ValidationException::withMessages(['assigned_to' => 'Select authorized personnel from this church.']);
            }
        }
        if (isset($data['due_at'])) {
            $data['due_at'] = CarbonImmutable::parse($data['due_at'])->utc();
            if ($data['due_at']->lessThanOrEqualTo(now())) {
                throw ValidationException::withMessages(['due_at' => 'The due date must be in the future.']);
            }
        }

        return $data;
    }

    private function mutate(Request $request, int $case, Closure $callback, int $status = 200): JsonResponse
    {
        $result = DB::transaction(function () use ($request, $case, $callback) {
            $actor = $request->user();
            $record = Access::cases(MemberFollowUp::query(), $actor)->lockForUpdate()->findOrFail($case);
            abort_unless(Access::canWork($actor, $record->assigned_to), 403);
            abort_if($record->resolved_at !== null, 409, 'This case is resolved.');

            return $callback($record);
        });

        return response()->json(['data' => $result], $status);
    }

    private function updateCase(MemberFollowUp $record, string $event, array $data): void
    {
        $audited = array_diff(array_keys($data), ['referral_reason']);
        $before = Arr::only($record->getAttributes(), $audited);
        $record->update($data);
        if ($record->wasChanged()) {
            AuditTrail::record('member_follow_up.'.$event, $record, $before, Arr::only($record->getAttributes(), $audited));
        }
    }

    private function paginated(LengthAwarePaginator $page): JsonResponse
    {
        return response()->json([
            'data' => $page->items(),
            'links' => ['prev' => $page->previousPageUrl(), 'next' => $page->nextPageUrl()],
            'meta' => Arr::only($page->toArray(), ['current_page', 'last_page', 'per_page', 'total']),
        ]);
    }
}
