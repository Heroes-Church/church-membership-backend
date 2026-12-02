<?php

namespace App\Services;

use App\Models\AttendanceMonitoringPeriod;
use App\Models\AttendanceRecord;
use App\Models\MemberFollowUp;
use App\Models\MemberFollowUpDeferral;
use App\Models\MemberProfile;
use App\Models\MemberStatus;
use App\Support\CurrentChurch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

class MemberAttendanceMonitoring
{
    public readonly string $timezone;
    public readonly int $months;
    public readonly CarbonImmutable $localNow;
    public readonly CarbonImmutable $windowStart;
    public readonly CarbonImmutable $windowEnd;

    public function __construct(private readonly CurrentChurch $church)
    {
        $this->timezone = config('member-follow-ups.timezone');
        $this->months = max(1, (int) config('member-follow-ups.threshold_months'));
        $this->localNow = CarbonImmutable::now($this->timezone);
        $this->windowEnd = $this->localNow->startOfMonth();
        $this->windowStart = $this->windowEnd->subMonthsNoOverflow($this->months);
    }

    public function enrich(Builder $members, bool $dueOnly = false): Builder
    {
        $church = $this->church->id();
        $codes = array_diff(config('member-follow-ups.recognized_active_statuses', []), ['unclassified']);
        $statuses = MemberStatus::query()->where('church_id', $church)->whereIn('code', $codes)->select('id');

        $attendance = AttendanceRecord::query()
            ->join('attendance_sessions as monitored_session', function (JoinClause $join): void {
                $join->on('monitored_session.id', '=', 'attendance_records.attendance_session_id')
                    ->on('monitored_session.church_id', '=', 'attendance_records.church_id');
            })
            ->where('attendance_records.church_id', $church)
            ->where('attendance_records.check_in_method', 'manual')
            ->whereNotNull('attendance_records.checked_in_by')
            ->where('attendance_records.checked_in_at', '<=', $this->localNow->utc())
            ->whereColumn('attendance_records.checked_in_at', '>=', 'monitored_session.started_at')
            ->where(function (Builder $query): void {
                $query->where(function (Builder $open): void {
                    $open->where('monitored_session.status', 'open')->whereNull('monitored_session.ended_at');
                })->orWhere(function (Builder $closed): void {
                    $closed->where('monitored_session.status', 'closed')
                        ->whereColumn('attendance_records.checked_in_at', '<=', 'monitored_session.ended_at');
                });
            })
            ->selectRaw('attendance_records.member_id, MAX(attendance_records.checked_in_at) as last_attended_at')
            ->groupBy('attendance_records.member_id');

        $coverageStart = $this->certifiedCoverageStart($church);

        $deferrals = MemberFollowUpDeferral::query()
            ->where('church_id', $church)
            ->where('review_on', '>', $this->localNow->toDateString())
            ->whereColumn('member_id', 'members.id');
        $cases = MemberFollowUp::query()->where('church_id', $church)->whereColumn('member_id', 'members.id');
        $priorEpisode = (clone $cases)->where(function (Builder $query): void {
            $query->whereNull('resolved_at')->orWhereColumn('triggered_at', '>=', 'individual_attendance.last_attended_at');
        });
        $windowStartUtc = $this->windowStart->utc()->toDateTimeString();

        $members->select('members.*')->leftJoinSub($attendance, 'individual_attendance', 'individual_attendance.member_id', '=', 'members.id')
            ->with('membershipStatus')
            ->addSelect('individual_attendance.last_attended_at')
            ->addSelect([
                'monitoring_recognized' => (clone $statuses)->whereColumn('member_statuses.id', 'members.member_status_id')->limit(1),
                'monitoring_deferred_until' => (clone $deferrals)->orderByDesc('review_on')->select('review_on')->limit(1),
                'monitoring_existing_case' => (clone $priorEpisode)->select('id')->limit(1),
                'monitoring_case_status' => (clone $cases)->orderByRaw('CASE WHEN resolved_at IS NULL THEN 0 ELSE 1 END')
                    ->latest('id')->select('status')->limit(1),
            ])
            ->selectRaw('? as monitoring_coverage_start', [$coverageStart]);

        if ($dueOnly) {
            $members->whereRaw('? is not null', [$coverageStart])
                ->whereNull('members.archived_at')
                ->whereIn('members.member_status_id', $statuses)
                ->where('members.date_joined', '<=', $windowStartUtc)
                ->whereColumn('individual_attendance.last_attended_at', '>=', 'members.date_joined')
                ->where('individual_attendance.last_attended_at', '<', $windowStartUtc)
                ->whereNotExists($deferrals->toBase())
                ->whereNotExists($priorEpisode->toBase());
        }

        return $members;
    }

    private function certifiedCoverageStart(int $church): ?string
    {
        $start = $this->windowStart->toDateString();
        $end = $this->windowEnd->toDateString();
        $periods = AttendanceMonitoringPeriod::query()
            ->where('church_id', $church)
            ->where('ends_before', '>', $start)
            ->where('starts_on', '<', $end)
            ->orderBy('starts_on')
            ->get(['starts_on', 'ends_before']);

        $coveredUntil = $start;
        foreach ($periods as $period) {
            if ($period->starts_on > $coveredUntil) {
                return null;
            }
            $coveredUntil = max($coveredUntil, $period->ends_before);
            if ($coveredUntil >= $end) {
                return $start;
            }
        }

        return null;
    }

    public function summary(MemberProfile $member): array
    {
        $last = $member->last_attended_at ? CarbonImmutable::parse($member->last_attended_at, 'UTC') : null;
        $joined = $member->date_joined ? CarbonImmutable::parse($member->date_joined, 'UTC') : null;
        $recent = $last && $joined && $last->greaterThanOrEqualTo($joined) && $last->greaterThanOrEqualTo($this->windowStart);

        [$status, $reason] = match (true) {
            $member->archived_at !== null => ['not_monitored', 'archived'],
            !$member->monitoring_recognized => ['not_monitored', 'not_recognized_active'],
            !$joined => ['insufficient_attendance_data', 'unknown_membership_start'],
            !$last || $last->lessThan($joined) => ['insufficient_attendance_data', 'no_verified_attendance_since_joining'],
            $recent => ['recently_attended', 'check_in_within_window'],
            $joined->greaterThan($this->windowStart) => ['insufficient_attendance_data', 'membership_started_inside_window'],
            !$member->monitoring_coverage_start => ['insufficient_attendance_data', 'missing_certified_coverage'],
            default => ['follow_up_due', 'completed_months_without_check_in'],
        };

        return [
            'last_verified_attendance_at' => $last?->toISOString(),
            'attendance_status' => $status,
            'eligibility_reason' => $reason,
            'may_start_follow_up' => $status === 'follow_up_due' && !$member->monitoring_deferred_until && !$member->monitoring_existing_case,
            'deferred_until' => $member->monitoring_deferred_until,
            'case_already_recorded' => (bool) $member->monitoring_existing_case,
            'coverage_start' => $member->monitoring_coverage_start,
            'window_starts_on' => $this->windowStart->toDateString(),
            'window_ends_before' => $this->windowEnd->toDateString(),
            'threshold_months' => $this->months,
            'timezone' => $this->timezone,
        ];
    }
}
