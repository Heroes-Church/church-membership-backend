<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Church;
use App\Models\MemberFollowUp;
use App\Models\MemberProfile;
use App\Models\MemberStatus;
use App\Models\MembershipProcessEnrollment as Enrollment;
use App\Models\Ministry;
use App\Models\VisitorProfile;
use App\Services\MemberAttendanceMonitoring;
use App\Support\AuditTrail;
use App\Support\CurrentChurch;
use App\Support\FollowUpAccess;
use App\Support\MembershipEnrollmentAccess as Access;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReportsController extends Controller
{
    public function attendance(Request $request, MemberAttendanceMonitoring $monitor): JsonResponse
    {
        $user = $request->user();
        FollowUpAccess::assertChurch($user);
        abort_unless($user->can('attendance.reports.view'), 403);

        [$from, $to, $start, $end, $previousStart, $previousEnd, $timezone] = $this->parseDateRange($request, $monitor);
        $filters = $request->validate([
            'session_type' => ['sometimes', Rule::in(['all', 'sunday_service', 'event'])],
            'attendance_mode' => ['sometimes', Rule::in(['all', 'in_person', 'online'])],
            'export' => ['sometimes', 'boolean'],
        ]);

        $sessionType = $filters['session_type'] ?? 'all';
        $attendanceMode = $filters['attendance_mode'] ?? 'all';

        $sessions = AttendanceSession::query()
            ->whereBetween('started_at', [$previousStart->utc(), $end->utc()])
            ->where('started_at', '<=', now())
            ->when($sessionType !== 'all', fn ($q) => $q->where('session_type', $sessionType))
            ->orderBy('started_at')
            ->get(['id', 'title', 'started_at', 'session_type', 'congregation', 'status']);

        $sessionIds = $sessions->pluck('id')->all();
        $records = $sessionIds === []
            ? collect()
            : AttendanceRecord::query()
                ->whereIn('attendance_session_id', $sessionIds)
                ->where('checked_in_at', '<=', now())
                ->when($attendanceMode !== 'all', fn ($q) => $q->where('attendance_mode', $attendanceMode))
                ->get([
                    'id',
                    'attendance_session_id',
                    'member_id',
                    'attendance_identity_id',
                    'check_in_method',
                    'attendance_mode',
                    'guest_first_name',
                ]);

        $recordsBySession = $records->groupBy('attendance_session_id');
        $startUtc = $start->utc();

        $currentSessions = collect();
        $previousTotal = 0;

        foreach ($sessions as $session) {
            $sessionRecords = $recordsBySession->get($session->id, collect());
            if ($session->started_at->lt($startUtc)) {
                $previousTotal += $sessionRecords->count();
                continue;
            }
            $currentSessions->push($session);
        }

        $totalCheckIns = 0;
        $visitorCheckIns = 0;
        $uniqueKeys = [];
        $modeCounts = ['in_person' => 0, 'online' => 0];
        $methodCounts = ['qr' => 0, 'self' => 0, 'public' => 0, 'manual' => 0];

        $durationDays = (int) $start->diffInDays($end->startOfDay()) + 1;
        $granularity = $durationDays <= 31 ? 'day' : ($durationDays <= 180 ? 'week' : 'month');
        $buckets = [];

        $sessionRows = [];

        foreach ($currentSessions as $session) {
            $sessionRecords = $recordsBySession->get($session->id, collect());
            $localDate = $session->started_at->toImmutable()->timezone($timezone);
            $bucketKey = match ($granularity) {
                'day' => $localDate->format('Y-m-d'),
                'week' => $localDate->startOfWeek()->format('Y-m-d'),
                'month' => $localDate->format('Y-m'),
            };
            $bucketLabel = match ($granularity) {
                'day' => $localDate->format('M j'),
                'week' => $localDate->startOfWeek()->format('M j'),
                'month' => $localDate->format('M Y'),
            };

            if (! isset($buckets[$bucketKey])) {
                $buckets[$bucketKey] = [
                    'date' => $bucketKey,
                    'label' => $bucketLabel,
                    'english_sunday' => 0,
                    'tagalog_sunday' => 0,
                    'events' => 0,
                    'members' => 0,
                    'visitors' => 0,
                    'unlinked_guests' => 0,
                    'total' => 0,
                ];
            }

            $sMembers = 0;
            $sVisitors = 0;
            $sUnlinked = 0;
            $sInPerson = 0;
            $sOnline = 0;

            foreach ($sessionRecords as $rec) {
                $totalCheckIns++;
                $mode = $rec->attendance_mode === 'online' ? 'online' : 'in_person';
                $modeCounts[$mode]++;
                if ($mode === 'online') {
                    $sOnline++;
                } else {
                    $sInPerson++;
                }

                $method = $rec->check_in_method ?? 'manual';
                if (! array_key_exists($method, $methodCounts)) {
                    $methodCounts[$method] = 0;
                }
                $methodCounts[$method]++;

                if ($rec->member_id !== null) {
                    $sMembers++;
                    $uniqueKeys['m:'.$rec->member_id] = true;
                } elseif ($rec->attendance_identity_id !== null) {
                    $sVisitors++;
                    $visitorCheckIns++;
                    $uniqueKeys['i:'.$rec->attendance_identity_id] = true;
                } else {
                    $sUnlinked++;
                    $visitorCheckIns++;
                    $uniqueKeys['r:'.$rec->id] = true;
                }
            }

            $count = $sessionRecords->count();
            $buckets[$bucketKey]['total'] += $count;
            $buckets[$bucketKey]['members'] += $sMembers;
            $buckets[$bucketKey]['visitors'] += $sVisitors;
            $buckets[$bucketKey]['unlinked_guests'] += $sUnlinked;

            if ($session->session_type === 'event') {
                $buckets[$bucketKey]['events'] += $count;
            } elseif ($session->congregation === 'tagalog') {
                $buckets[$bucketKey]['tagalog_sunday'] += $count;
            } else {
                $buckets[$bucketKey]['english_sunday'] += $count;
            }

            $sessionRows[] = [
                'id' => $session->id,
                'title' => $session->title,
                'started_at' => $session->started_at->toIso8601String(),
                'session_type' => $session->session_type ?? 'sunday_service',
                'congregation' => $session->congregation,
                'total' => $count,
                'members' => $sMembers,
                'visitors' => $sVisitors,
                'unlinked_guests' => $sUnlinked,
                'in_person' => $sInPerson,
                'online' => $sOnline,
            ];
        }

        ksort($buckets);
        usort($sessionRows, fn (array $a, array $b) => strcmp($b['started_at'], $a['started_at']));

        $sessionsCount = $currentSessions->count();
        $averagePerSession = $sessionsCount > 0 ? round($totalCheckIns / $sessionsCount, 1) : 0.0;
        $changePercent = $previousTotal > 0
            ? round((($totalCheckIns - $previousTotal) / $previousTotal) * 100, 1)
            : ($totalCheckIns > 0 ? 100.0 : 0.0);

        if ($request->boolean('export')) {
            $this->auditExport('attendance', $from, $to);
        }

        return response()->json([
            'period' => [
                'from' => $from,
                'to' => $to,
                'previous_from' => $previousStart->toDateString(),
                'previous_to' => $previousEnd->toDateString(),
                'timezone' => $timezone,
                'granularity' => $granularity,
            ],
            'summary' => [
                'total_check_ins' => $totalCheckIns,
                'previous_total_check_ins' => $previousTotal,
                'change_percent' => $changePercent,
                'sessions_count' => $sessionsCount,
                'average_per_session' => $averagePerSession,
                'unique_attendees' => count($uniqueKeys),
                'visitor_check_ins' => $visitorCheckIns,
            ],
            'trend' => array_values($buckets),
            'by_mode' => [
                ['key' => 'in_person', 'label' => 'In Person', 'count' => $modeCounts['in_person']],
                ['key' => 'online', 'label' => 'Online', 'count' => $modeCounts['online']],
            ],
            'by_method' => [
                ['key' => 'qr', 'label' => 'Digital ID QR', 'count' => $methodCounts['qr']],
                ['key' => 'self', 'label' => 'Signed-in Self Check-In', 'count' => $methodCounts['self']],
                ['key' => 'public', 'label' => 'Walk-in Public Link', 'count' => $methodCounts['public']],
                ['key' => 'manual', 'label' => 'Staff Manual', 'count' => $methodCounts['manual']],
            ],
            'sessions' => $sessionRows,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function membership(Request $request, MemberAttendanceMonitoring $monitor): JsonResponse
    {
        $user = $request->user();
        FollowUpAccess::assertChurch($user);
        abort_unless($user->can('members.view') || $user->can(Access::VIEW), 403);

        [$from, $to, $start, $end, , , $timezone] = $this->parseDateRange($request, $monitor);
        $churchId = app(CurrentChurch::class)->id();

        $statuses = MemberStatus::query()->orderBy('name')->get(['id', 'code', 'name']);
        $statusCounts = MemberProfile::query()
            ->whereNull('archived_at')
            ->selectRaw('member_status_id, COUNT(*) as total')
            ->groupBy('member_status_id')
            ->pluck('total', 'member_status_id');

        $membershipStatuses = $statuses->map(fn ($s) => [
            'code' => $s->code,
            'name' => $s->name,
            'count' => (int) $statusCounts->get($s->id, 0),
        ])->values()->all();

        $activeStatusId = $statuses->firstWhere('code', 'active')?->id;
        $activeMembers = $activeStatusId ? (int) $statusCounts->get($activeStatusId, 0) : 0;
        $totalMembers = MemberProfile::query()->whereNull('archived_at')->count();

        $joinedMembers = MemberProfile::query()
            ->whereNotNull('date_joined')
            ->whereBetween('date_joined', [$start->utc(), $end->utc()])
            ->get(['date_joined']);

        $archivedMembers = MemberProfile::query()
            ->whereNotNull('archived_at')
            ->whereBetween('archived_at', [$start->utc(), $end->utc()])
            ->get(['archived_at']);

        // Monthly net growth buckets covering the selected range
        $monthly = [];
        $cursor = $start->startOfMonth();
        $endMonth = $end->startOfMonth();
        while ($cursor->lte($endMonth)) {
            $key = $cursor->format('Y-m');
            $monthly[$key] = [
                'month' => $key,
                'label' => $cursor->format('M Y'),
                'joined' => 0,
                'archived' => 0,
            ];
            $cursor = $cursor->addMonth();
        }
        foreach ($joinedMembers as $m) {
            $key = CarbonImmutable::parse($m->date_joined, 'UTC')->timezone($timezone)->format('Y-m');
            if (isset($monthly[$key])) {
                $monthly[$key]['joined']++;
            }
        }
        foreach ($archivedMembers as $m) {
            $key = CarbonImmutable::parse($m->archived_at, 'UTC')->timezone($timezone)->format('Y-m');
            if (isset($monthly[$key])) {
                $monthly[$key]['archived']++;
            }
        }

        // Visitor classification breakdown (non-archived)
        $classificationCounts = VisitorProfile::query()
            ->whereNull('archived_at')
            ->selectRaw('classification, COUNT(*) as total')
            ->groupBy('classification')
            ->pluck('total', 'classification');

        $classificationLabels = [
            'newcomer' => 'Newcomer',
            'visiting_guest' => 'Visiting Guest',
            'undetermined' => 'Undetermined',
        ];
        $visitorClassifications = collect(VisitorProfile::CLASSIFICATIONS)->map(fn ($code) => [
            'code' => $code,
            'label' => $classificationLabels[$code] ?? $code,
            'count' => (int) $classificationCounts->get($code, 0),
        ])->values()->all();

        // Period funnel counts (strictly aggregated, no PII)
        $newVisitors = VisitorProfile::query()
            ->whereBetween('registered_at', [$start->utc(), $end->utc()])
            ->count();

        $willingCount = DB::table('visitor_willingness_events')
            ->where('church_id', $churchId)
            ->where('willing', true)
            ->whereBetween('confirmed_at', [$start->utc(), $end->utc()])
            ->distinct()
            ->count('visitor_profile_id');

        $enrolledCount = Enrollment::query()
            ->whereBetween('enrolled_at', [$start->utc(), $end->utc()])
            ->distinct()
            ->count('visitor_profile_id');

        $referredCount = Enrollment::query()
            ->whereNotNull('referred_at')
            ->whereBetween('referred_at', [$start->utc(), $end->utc()])
            ->distinct()
            ->count('visitor_profile_id');

        $approvalsInPeriod = DB::table('membership_final_decisions')
            ->where('church_id', $churchId)
            ->where('decision', 'approved')
            ->whereBetween('decided_at', [$start->utc(), $end->utc()])
            ->count();

        $declinesInPeriod = DB::table('membership_final_decisions')
            ->where('church_id', $churchId)
            ->where('decision', 'declined')
            ->whereBetween('decided_at', [$start->utc(), $end->utc()])
            ->count();

        $totalDecisions = $approvalsInPeriod + $declinesInPeriod;
        $approvalRate = $totalDecisions > 0 ? round(($approvalsInPeriod / $totalDecisions) * 100, 1) : null;

        // Current open pipeline by stage
        $openCounts = Enrollment::query()
            ->whereNull('closed_at')
            ->selectRaw('current_stage_id, COUNT(*) as total')
            ->groupBy('current_stage_id')
            ->pluck('total', 'current_stage_id');

        $activeRevisionId = DB::table('membership_workflow_revisions')
            ->where('church_id', $churchId)
            ->where('active', true)
            ->value('id');

        $stageIds = $openCounts->keys()->all();
        $stages = DB::table('membership_process_stages')
            ->where('church_id', $churchId)
            ->where(function ($q) use ($activeRevisionId, $stageIds): void {
                if ($activeRevisionId) {
                    $q->where('revision_id', $activeRevisionId);
                }
                if ($stageIds !== []) {
                    $q->orWhereIn('id', $stageIds);
                }
                if (! $activeRevisionId && $stageIds === []) {
                    $q->whereRaw('1 = 0');
                }
            })
            ->orderBy('position')
            ->get(['id', 'label']);

        $pipeline = $stages->map(fn ($stage) => [
            'stage_id' => $stage->id,
            'label' => $stage->label,
            'count' => (int) $openCounts->get($stage->id, 0),
        ])->values()->all();

        $activeEnrollments = (int) $openCounts->sum();

        if ($request->boolean('export')) {
            $this->auditExport('membership', $from, $to);
        }

        return response()->json([
            'period' => [
                'from' => $from,
                'to' => $to,
                'timezone' => $timezone,
            ],
            'summary' => [
                'active_members' => $activeMembers,
                'total_members' => $totalMembers,
                'joined_in_period' => $joinedMembers->count(),
                'archived_in_period' => $archivedMembers->count(),
                'new_visitors' => $newVisitors,
                'active_enrollments' => $activeEnrollments,
                'approvals_in_period' => $approvalsInPeriod,
                'declines_in_period' => $declinesInPeriod,
                'approval_rate' => $approvalRate,
            ],
            'funnel' => [
                ['key' => 'visitors', 'label' => 'Registered Visitors', 'count' => $newVisitors],
                ['key' => 'willing', 'label' => 'Confirmed Willing', 'count' => $willingCount],
                ['key' => 'enrolled', 'label' => 'Enrolled', 'count' => $enrolledCount],
                ['key' => 'referred', 'label' => 'Referred for Review', 'count' => $referredCount],
                ['key' => 'approved', 'label' => 'Approved Members', 'count' => $approvalsInPeriod],
            ],
            'pipeline' => $pipeline,
            'monthly_growth' => array_values($monthly),
            'membership_statuses' => $membershipStatuses,
            'visitor_classifications' => $visitorClassifications,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function followUp(Request $request, MemberAttendanceMonitoring $monitor): JsonResponse
    {
        $user = $request->user();
        FollowUpAccess::assertChurch($user);
        abort_unless($user->can(FollowUpAccess::VIEW_STATUS) || $user->can(FollowUpAccess::VIEW_DETAILS), 403);

        [$from, $to, $start, $end, , , $timezone] = $this->parseDateRange($request, $monitor);
        $churchId = app(CurrentChurch::class)->id();

        $openQuery = MemberFollowUp::query()->whereNull('resolved_at');
        $openCases = (clone $openQuery)->count();
        $awaitingFirstContact = (clone $openQuery)->doesntHave('attempts')->count();

        $openedInPeriod = MemberFollowUp::query()
            ->whereBetween('triggered_at', [$start->utc(), $end->utc()])
            ->get(['id', 'triggered_at', 'status']);

        $resolvedInPeriod = MemberFollowUp::query()
            ->whereNotNull('resolved_at')
            ->whereBetween('resolved_at', [$start->utc(), $end->utc()])
            ->get(['id', 'outcome']);

        // Average hours to first contact for cases triggered in period
        $openedIds = $openedInPeriod->pluck('id')->all();
        $avgHoursToFirstContact = null;
        if ($openedIds !== []) {
            $firstAttempts = DB::table('member_follow_up_attempts')
                ->where('church_id', $churchId)
                ->whereIn('member_follow_up_id', $openedIds)
                ->selectRaw('member_follow_up_id, MIN(attempted_at) as first_at')
                ->groupBy('member_follow_up_id')
                ->pluck('first_at', 'member_follow_up_id');

            $hours = [];
            foreach ($openedInPeriod as $case) {
                $firstAt = $firstAttempts->get($case->id);
                if ($firstAt && $case->triggered_at) {
                    $diffMinutes = max(0, CarbonImmutable::parse($case->triggered_at, 'UTC')->diffInMinutes(CarbonImmutable::parse($firstAt, 'UTC'), false));
                    $hours[] = $diffMinutes / 60;
                }
            }
            if ($hours !== []) {
                $avgHoursToFirstContact = round(array_sum($hours) / count($hours), 1);
            }
        }

        $resolvedCount = $resolvedInPeriod->count();
        $retainedCount = $resolvedInPeriod->where('outcome', 'membership_retained')->count();
        $retentionRate = $resolvedCount > 0 ? round(($retainedCount / $resolvedCount) * 100, 1) : null;

        // Status distribution (current open cases + resolved in period)
        $openByStatus = MemberFollowUp::query()
            ->whereNull('resolved_at')
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $statusLabels = [
            'pending' => 'Pending',
            'in_progress' => 'In Progress',
            'contacted' => 'Contacted',
            'unable_to_contact' => 'Unable to Contact',
            'resolved' => 'Resolved (in period)',
        ];
        $byStatus = [
            ['key' => 'pending', 'label' => $statusLabels['pending'], 'count' => (int) $openByStatus->get('pending', 0)],
            ['key' => 'in_progress', 'label' => $statusLabels['in_progress'], 'count' => (int) $openByStatus->get('in_progress', 0)],
            ['key' => 'contacted', 'label' => $statusLabels['contacted'], 'count' => (int) $openByStatus->get('contacted', 0)],
            ['key' => 'unable_to_contact', 'label' => $statusLabels['unable_to_contact'], 'count' => (int) $openByStatus->get('unable_to_contact', 0)],
            ['key' => 'resolved', 'label' => $statusLabels['resolved'], 'count' => $resolvedCount],
        ];

        $outcomeCounts = $resolvedInPeriod->groupBy('outcome')->map->count();
        $byOutcome = [
            ['key' => 'membership_retained', 'label' => 'Membership Retained', 'count' => (int) $outcomeCounts->get('membership_retained', 0)],
            ['key' => 'unable_to_contact', 'label' => 'Unable to Contact', 'count' => (int) $outcomeCounts->get('unable_to_contact', 0)],
            ['key' => 'referred_for_membership_review', 'label' => 'Referred for Review', 'count' => (int) $outcomeCounts->get('referred_for_membership_review', 0)],
        ];

        // Channel effectiveness across contact attempts in period
        $attempts = DB::table('member_follow_up_attempts')
            ->where('church_id', $churchId)
            ->whereBetween('attempted_at', [$start->utc(), $end->utc()])
            ->get(['contact_method', 'outcome']);

        $channelLabels = [
            'phone' => 'Phone Call',
            'text' => 'Text / SMS',
            'email' => 'Email',
            'in_person' => 'In Person',
            'other' => 'Other',
        ];
        $channelEffectiveness = [];
        foreach ($channelLabels as $method => $label) {
            $subset = $attempts->where('contact_method', $method);
            $count = $subset->count();
            $contacted = $subset->where('outcome', 'contacted')->count();
            $channelEffectiveness[] = [
                'key' => $method,
                'label' => $label,
                'attempts' => $count,
                'contacted' => $contacted,
                'contact_rate' => $count > 0 ? round(($contacted / $count) * 100, 1) : 0.0,
            ];
        }

        // Certified attendance coverage periods (no free-text reason exposed)
        $coveragePeriods = DB::table('attendance_monitoring_periods')
            ->where('church_id', $churchId)
            ->orderByDesc('starts_on')
            ->limit(12)
            ->get(['id', 'starts_on', 'ends_before', 'created_at'])
            ->map(fn ($p) => [
                'id' => $p->id,
                'starts_on' => $p->starts_on,
                'ends_before' => $p->ends_before,
                'created_at' => $p->created_at,
            ])->values()->all();

        if ($request->boolean('export')) {
            $this->auditExport('follow_up', $from, $to);
        }

        return response()->json([
            'period' => ['from' => $from, 'to' => $to, 'timezone' => $timezone],
            'summary' => [
                'open_cases' => $openCases,
                'awaiting_first_contact' => $awaitingFirstContact,
                'opened_in_period' => $openedInPeriod->count(),
                'resolved_in_period' => $resolvedCount,
                'avg_hours_to_first_contact' => $avgHoursToFirstContact,
                'retention_rate' => $retentionRate,
            ],
            'by_status' => $byStatus,
            'by_outcome' => $byOutcome,
            'channel_effectiveness' => $channelEffectiveness,
            'coverage_periods' => $coveragePeriods,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function ministries(Request $request, MemberAttendanceMonitoring $monitor): JsonResponse
    {
        $user = $request->user();
        FollowUpAccess::assertChurch($user);
        abort_unless($user->can('ministries.view') || $user->can('members.view'), 403);

        [$from, $to, $start, $end, , , $timezone] = $this->parseDateRange($request, $monitor);
        $churchId = app(CurrentChurch::class)->id();

        $activeMemberIds = MemberProfile::query()->whereNull('archived_at')->pluck('id');
        $totalActiveMembers = $activeMemberIds->count();

        $servingMembers = $activeMemberIds->isEmpty() ? 0 : DB::table('member_ministries')
            ->where('church_id', $churchId)
            ->whereNull('left_at')
            ->whereIn('member_id', $activeMemberIds)
            ->distinct()
            ->count('member_id');

        $lighthouseMembers = $activeMemberIds->isEmpty() ? 0 : DB::table('community_group_members')
            ->where('church_id', $churchId)
            ->whereNull('left_at')
            ->whereIn('member_id', $activeMemberIds)
            ->distinct()
            ->count('member_id');

        $pendingInterestsTotal = DB::table('member_interests')
            ->where('church_id', $churchId)
            ->where('status', 'pending')
            ->count();

        $servingRate = $totalActiveMembers > 0 ? round(($servingMembers / $totalActiveMembers) * 100, 1) : 0.0;
        $lighthouseRate = $totalActiveMembers > 0 ? round(($lighthouseMembers / $totalActiveMembers) * 100, 1) : 0.0;

        $activeVolunteersByMinistry = DB::table('member_ministries')
            ->where('church_id', $churchId)
            ->whereNull('left_at')
            ->selectRaw('ministry_id, COUNT(DISTINCT member_id) as total')
            ->groupBy('ministry_id')
            ->pluck('total', 'ministry_id');

        $joinedVolunteersByMinistry = DB::table('member_ministries')
            ->where('church_id', $churchId)
            ->whereBetween('joined_at', [$from, $to])
            ->selectRaw('ministry_id, COUNT(*) as total')
            ->groupBy('ministry_id')
            ->pluck('total', 'ministry_id');

        $pendingInterestsByMinistry = DB::table('member_interests')
            ->where('church_id', $churchId)
            ->where('status', 'pending')
            ->selectRaw('ministry_id, COUNT(*) as total')
            ->groupBy('ministry_id')
            ->pluck('total', 'ministry_id');

        $ministries = Ministry::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($m) => [
                'id' => $m->id,
                'name' => $m->name,
                'active_volunteers' => (int) $activeVolunteersByMinistry->get($m->id, 0),
                'joined_in_period' => (int) $joinedVolunteersByMinistry->get($m->id, 0),
                'pending_interests' => (int) $pendingInterestsByMinistry->get($m->id, 0),
            ])
            ->sortByDesc('active_volunteers')
            ->values()
            ->all();

        $activeByLighthouse = DB::table('community_group_members')
            ->where('church_id', $churchId)
            ->whereNull('left_at')
            ->selectRaw('community_group_id, COUNT(DISTINCT member_id) as total')
            ->groupBy('community_group_id')
            ->pluck('total', 'community_group_id');

        $joinedByLighthouse = DB::table('community_group_members')
            ->where('church_id', $churchId)
            ->whereBetween('joined_at', [$start->utc(), $end->utc()])
            ->selectRaw('community_group_id, COUNT(*) as total')
            ->groupBy('community_group_id')
            ->pluck('total', 'community_group_id');

        $lighthouses = DB::table('community_groups')
            ->where('church_id', $churchId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($g) => [
                'id' => $g->id,
                'name' => $g->name,
                'active_members' => (int) $activeByLighthouse->get($g->id, 0),
                'joined_in_period' => (int) $joinedByLighthouse->get($g->id, 0),
            ])
            ->sortByDesc('active_members')
            ->values()
            ->all();

        if ($request->boolean('export')) {
            $this->auditExport('ministries', $from, $to);
        }

        return response()->json([
            'period' => ['from' => $from, 'to' => $to, 'timezone' => $timezone],
            'summary' => [
                'active_members' => $totalActiveMembers,
                'serving_members' => $servingMembers,
                'serving_rate' => $servingRate,
                'lighthouse_members' => $lighthouseMembers,
                'lighthouse_rate' => $lighthouseRate,
                'pending_interests' => $pendingInterestsTotal,
            ],
            'ministries' => $ministries,
            'lighthouses' => $lighthouses,
        ])->header('Cache-Control', 'private, no-store');
    }

    private function parseDateRange(Request $request, MemberAttendanceMonitoring $monitor): array
    {
        $timezone = $monitor->timezone;
        $today = $monitor->localNow->toDateString();
        $defaultFrom = $monitor->localNow->subDays(29)->toDateString();

        $filters = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
        ]);

        $from = $filters['from'] ?? $defaultFrom;
        $to = $filters['to'] ?? $today;

        if ($to < $from) {
            throw ValidationException::withMessages(['to' => ['The end date must be on or after the start date.']]);
        }
        if ($to > $today) {
            throw ValidationException::withMessages(['to' => ['The end date may not be in the future.']]);
        }

        $start = CarbonImmutable::createFromFormat('!Y-m-d', $from, $timezone);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $to, $timezone)->endOfDay();

        if ($end->startOfDay()->gt($start->addYearsNoOverflow(5))) {
            throw ValidationException::withMessages(['to' => ['The selected reporting period may not exceed five years.']]);
        }

        $durationDays = (int) $start->diffInDays($end->startOfDay()) + 1;
        $previousEnd = $start->subDay()->endOfDay();
        $previousStart = $previousEnd->subDays($durationDays - 1)->startOfDay();

        return [$from, $to, $start, $end, $previousStart, $previousEnd, $timezone];
    }

    private function auditExport(string $report, string $from, string $to): void
    {
        $church = Church::query()->find(app(CurrentChurch::class)->id());
        if ($church) {
            AuditTrail::record('reports.exported', $church, [], [
                'report' => $report,
                'from' => $from,
                'to' => $to,
            ]);
        }
    }
}
