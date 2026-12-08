<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{AttendanceRecord, AttendanceSession, MemberFollowUp, MemberProfile, MemberStatus, MembershipProcessEnrollment as Enrollment, MinistryInterest, User, VisitorIdentityOperation as Operation, VisitorProfile};
use App\Services\{AttendanceIdentityService, MemberAttendanceMonitoring, MembershipEnrollmentService};
use App\Support\{FollowUpAccess, MembershipEnrollmentAccess as Access};
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class DashboardController extends Controller
{
    public function show(Request $request, MemberAttendanceMonitoring $monitor)
    {
        $user = $request->user();
        FollowUpAccess::assertChurch($user);
        $admin = $user->hasRole('Admin');
        if (!$admin && $user->hasRole('Guest')) {
            return response()->json($this->guest($user, $monitor))
                ->header('Cache-Control', 'private, no-store');
        }
        $data = $admin ? $this->admin($user, $monitor) : $this->member($user);
        return response()->json(['admin' => $admin, 'timezone' => $monitor->timezone] + $data)
            ->header('Cache-Control', 'private, no-store');
    }

    private function attendance(User $user)
    {
        $profile = $user->memberProfile()->whereNull('archived_at')->first();
        return AttendanceRecord::query()->whereNotNull('checked_in_by')
            ->where('checked_in_at', '<=', now())
            ->where(function ($q) use ($profile) {
                $q->whereRaw('1 = 0');
                if ($profile) {
                    $q->orWhere('member_id', $profile->id)
                        ->orWhereIn('attendance_identity_id', $profile->attendanceIdentity()->select('id'));
                }
            })->whereHas('session')->with('session:id,title,started_at')->latest('checked_in_at')->orderByDesc('id')->lazy(100)
            ->filter(fn ($r) => $r->session->started_at->copy()->timezone(config('member-follow-ups.timezone'))->isSunday());
    }

    private function entry($r): array
    {
        return ['id' => $r->id, 'service' => $r->session->title, 'started_at' => $r->session->started_at];
    }

    public function history(Request $request)
    {
        FollowUpAccess::assertChurch($request->user());
        abort_if($request->user()->hasRole('Guest'), 403);
        $page = (int) ($request->validate(['page' => ['sometimes','integer','min:1','max:100000']])['page'] ?? 1);
        $entries = $this->attendance($request->user())->skip(($page-1)*20)->take(21)->map(fn ($r) => $this->entry($r))->values()->all();
        $rows = new Paginator($entries, 20, $page, ['path' => $request->url()]);
        return response()->json($rows)->header('Cache-Control', 'private, no-store');
    }

    public function attendanceTrend(Request $request, MemberAttendanceMonitoring $monitor)
    {
        $user = $request->user();
        FollowUpAccess::assertChurch($user);
        abort_unless($user->can('attendance.reports.view'), 403);
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'method' => ['sometimes', Rule::in(['all', 'manual', 'qr'])],
            'session_type' => ['sometimes', Rule::in(['all', 'sunday_service', 'event'])],
        ]);
        if ($filters['to'] > $monitor->localNow->toDateString()) {
            throw ValidationException::withMessages([
                'to' => ['The end date may not be in the future.'],
            ]);
        }

        $timezone = $monitor->timezone;
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $filters['from'], $timezone);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $filters['to'], $timezone)->endOfDay();
        $periodEnd = $end->startOfDay();
        $duration = (int) $start->diffInDays($periodEnd) + 1;
        if ($periodEnd->gt($start->addYearsNoOverflow(5))) {
            throw ValidationException::withMessages([
                'to' => ['The selected attendance period may not exceed five years.'],
            ]);
        }

        $previousEnd = $start->subDay()->endOfDay();
        $previousStart = $previousEnd->subDays($duration - 1)->startOfDay();
        $method = $filters['method'] ?? 'all';
        $sessionType = $filters['session_type'] ?? 'all';
        $sessions = AttendanceSession::query()
            ->whereBetween('started_at', [$previousStart->utc(), $end->utc()])
            ->where('started_at', '<=', now())
            ->when($sessionType !== 'all', fn ($query) => $query->where('session_type', $sessionType))
            ->withCount(['records as attendees' => fn ($query) => $query
                ->where(function ($attendees): void {
                    $attendees->whereNotNull('checked_in_by')
                        ->orWhereNotNull('guest_first_name');
                })
                ->where('checked_in_at', '<=', now())
                ->when($method !== 'all', fn ($query) => $query->where('check_in_method', $method))])
            ->get(['id', 'started_at', 'session_type', 'congregation']);

        $bucketCount = $duration <= 31
            ? $duration
            : ($duration <= 180
                ? min(60, (int) ceil($duration / 7))
                : min(60, max(1, (int) round($duration * 12 / 365.2425))));
        $currentSeries = array_fill(0, $bucketCount, 0);
        $previousSeries = array_fill(0, $bucketCount, 0);
        $currentTotal = 0;
        $previousTotal = 0;
        $series = [
            'events' => array_fill(0, $bucketCount, 0),
            'tagalog_sunday_service' => array_fill(0, $bucketCount, 0),
            'english_sunday_service' => array_fill(0, $bucketCount, 0),
        ];
        $unclassifiedTotal = 0;

        foreach ($sessions as $session) {
            $localDate = $session->started_at->copy()->timezone($timezone)->startOfDay();
            $isCurrent = $localDate->betweenIncluded($start, $end->startOfDay());
            $periodStart = $isCurrent ? $start : $previousStart;
            $dayIndex = (int) $periodStart->diffInDays($localDate);
            $bucket = min($bucketCount - 1, (int) floor($dayIndex * $bucketCount / $duration));
            $attendees = (int) $session->attendees;

            if ($isCurrent) {
                $currentSeries[$bucket] += $attendees;
                $currentTotal += $attendees;
                if ($session->session_type === 'event') {
                    $series['events'][$bucket] += $attendees;
                } elseif ($session->congregation === 'tagalog') {
                    $series['tagalog_sunday_service'][$bucket] += $attendees;
                } elseif ($session->congregation === 'english') {
                    $series['english_sunday_service'][$bucket] += $attendees;
                } else {
                    $unclassifiedTotal += $attendees;
                }
            } elseif ($localDate->betweenIncluded($previousStart, $previousEnd->startOfDay())) {
                $previousSeries[$bucket] += $attendees;
                $previousTotal += $attendees;
            }
        }

        $change = $previousTotal > 0
            ? round((($currentTotal - $previousTotal) / $previousTotal) * 100, 1)
            : ($currentTotal === 0 ? 0.0 : null);
        $trend = $currentTotal > $previousTotal ? 'up' : ($currentTotal < $previousTotal ? 'down' : 'maintained');
        $labels = [];
        for ($index = 0; $index < $bucketCount; $index++) {
            $offset = (int) floor($index * $duration / $bucketCount);
            $labels[] = $start->addDays($offset)->format($duration > 180 ? 'M Y' : 'M j');
        }

        return response()->json([
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'method' => $method,
            'session_type' => $sessionType,
            'total' => $currentTotal,
            'previous_total' => $previousTotal,
            'change_percent' => $change,
            'trend' => $trend,
            'labels' => $labels,
            'current' => $currentSeries,
            'previous' => $previousSeries,
            'series' => $series,
            'unclassified_total' => $unclassifiedTotal,
        ])->header('Cache-Control', 'private, no-store');
    }

    private function member(User $user): array
    {
        $p = $user->memberProfile()->whereNull('archived_at')->first();
        $visitor = VisitorProfile::where('user_id', $user->id)->whereNull('archived_at')->first();
        $enrollment = $visitor?->openEnrollment;
        $stage = $enrollment ? DB::table('membership_process_stages')->where('church_id', $user->church_id)
            ->where('id', $enrollment->current_stage_id)->value('label') : null;
        $milestones = [];
        if ($enrollment) {
            $latest = DB::table('membership_stage_progress')->where('church_id', $user->church_id)
                ->where('enrollment_id', $enrollment->id)->groupBy('requirement_id')->selectRaw('MAX(id)');
            $milestones = DB::table('membership_stage_progress as progress')
                ->join('membership_stage_requirements as requirement', 'requirement.id', '=', 'progress.requirement_id')
                ->where('requirement.church_id', $user->church_id)->whereIn('progress.id', $latest)
                ->where('progress.result', 'verified')->orderBy('progress.verified_at')->orderBy('progress.id')
                ->pluck('requirement.label');
        }
        $groups = DB::table('community_group_members as m')->join('community_groups as g','g.id','=','m.community_group_id')
            ->where('m.church_id',$user->church_id)->where('g.church_id',$user->church_id)
            ->where('m.member_id',$p?->id ?? 0)->whereNull('m.left_at')->where('g.is_active',true)
            ->orderBy('g.name')->get(['g.id','g.name','g.description']);
        $ministries = $p?->ministryParticipations()->whereNull('left_at')->pluck('ministry_id') ?? collect();
        $memberMinistries = \App\Models\Ministry::whereIn('id', $ministries)->where('is_active', true)
            ->orderBy('name')->get(['id', 'name']);
        $target = fn ($table, $column, $ids) => DB::table($table)->select('announcement_id')->whereIn($column,$ids);
        $ownGroups = $target('announcement_community_groups','community_group_id',$groups->pluck('id'));
        $ownMinistries = $target('announcement_ministries','ministry_id',$ministries);
        $published = DB::table('announcements')->where('church_id',$user->church_id)->where('is_active',true)
            ->where('published_at','<=',now());
        $notices = (clone $published)->where(function ($q) use ($ownGroups,$ownMinistries) {
            $q->where(function ($all) {
                $all->whereNotIn('id',DB::table('announcement_community_groups')->select('announcement_id'))
                    ->whereNotIn('id',DB::table('announcement_ministries')->select('announcement_id'));
            })->orWhereIn('id',$ownGroups)->orWhereIn('id',$ownMinistries);
        })->latest('published_at')->orderByDesc('id')->limit(3)->get(['id','title','body','published_at']);
        $notices->each(function ($n) {
            $n->body = Str::limit(strip_tags($n->body), 180);
            $n->published_at = CarbonImmutable::parse($n->published_at, config('app.timezone'))->toIso8601String();
        });
        $gathering = (clone $published)->whereIn('id',$ownGroups)->where('confirmed_gathering_at','>=',now())
            ->orderBy('confirmed_gathering_at')->orderBy('id')->first(['title','confirmed_gathering_at']);
        if ($gathering) {
            $gathering->confirmed_gathering_at = CarbonImmutable::parse($gathering->confirmed_gathering_at, config('app.timezone'))->toIso8601String();
        }
        $fields = ['first_name'=>'First name','last_name'=>'Last name','contact_number'=>'Contact number','city_municipality'=>'City or municipality'];
        $profile = collect($fields)->mapWithKeys(fn ($label,$key) => [$label => $p?->$key]);
        $last = $this->attendance($user)->first();
        return ['name'=>$user->name,'membership'=>$p?->membershipStatus?->name,'stage'=>$enrollment?->status === 'referred_for_review' ? 'Awaiting final confirmation' : $stage,
            'groups'=>$groups,'announcements'=>$notices,'gathering'=>$gathering,'latest'=>$last ? $this->entry($last) : null,
            'digital_id'=> AttendanceIdentityService::eligibleForOwnId($user) && (bool)$p,'profile'=>$profile,
            'ministries'=>$memberMinistries, 'milestones'=>$milestones, 'enrolled'=>(bool) $enrollment,
            'missing'=>$profile->filter(fn ($v) => blank($v))->keys(),'links'=>$this->links($user)];
    }

    private function guest(User $user, MemberAttendanceMonitoring $monitor): array
    {
        $workflow = app(MembershipEnrollmentService::class);
        $visitor = VisitorProfile::where('user_id', $user->id)->first();
        $activeVisitor = $visitor && $visitor->archived_at === null ? $visitor : null;
        $enrollment = $activeVisitor?->openEnrollment;
        $revision = $workflow->activeRevision();
        $processStages = $revision
            ? $workflow->stages((int) $revision->id)->pluck('label')->values()->all()
            : [];

        $enrollmentData = null;
        if ($enrollment) {
            $stages = $workflow->stages((int) $enrollment->revision_id)->get(['id', 'label', 'position']);
            $currentStage = $stages->firstWhere('id', $enrollment->current_stage_id);
            $currentPosition = $currentStage?->position ?? -1;

            $latest = DB::table('membership_stage_progress')->where('church_id', $user->church_id)
                ->where('enrollment_id', $enrollment->id)->groupBy('requirement_id')->selectRaw('MAX(id)');
            $milestones = DB::table('membership_stage_progress as progress')
                ->join('membership_stage_requirements as requirement', 'requirement.id', '=', 'progress.requirement_id')
                ->where('requirement.church_id', $user->church_id)->whereIn('progress.id', $latest)
                ->where('progress.result', 'verified')->orderBy('progress.verified_at')->orderBy('progress.id')
                ->pluck('requirement.label')->values()->all();

            $enrollmentData = [
                'status' => $enrollment->status,
                'stage' => $enrollment->status === 'referred_for_review'
                    ? 'Awaiting final confirmation'
                    : ($currentStage?->label ?? 'In progress'),
                'stages' => $stages->map(fn ($s) => [
                    'label' => $s->label,
                    'current' => (int) $s->id === (int) $enrollment->current_stage_id,
                    'completed' => $s->position < $currentPosition,
                ])->values()->all(),
                'milestones' => $milestones,
            ];
        }

        $willingnessEvent = $activeVisitor?->willingness_event_id
            ? $workflow->records('visitor_willingness_events')->find($activeVisitor->willingness_event_id)
            : null;
        $willingness = $willingnessEvent ? [
            'willing' => (bool) $willingnessEvent->willing,
            'confirmed_at' => CarbonImmutable::parse($willingnessEvent->confirmed_at, 'UTC')->toIso8601String(),
        ] : null;

        $lastDecision = null;
        if (!$enrollment && $activeVisitor) {
            $latestDecision = DB::table('membership_final_decisions as d')
                ->join('membership_process_enrollments as e', 'e.id', '=', 'd.enrollment_id')
                ->where('d.church_id', $user->church_id)
                ->where('e.church_id', $user->church_id)
                ->where('e.visitor_profile_id', $activeVisitor->id)
                ->orderByDesc('d.decided_at')
                ->orderByDesc('d.id')
                ->first(['d.decision', 'd.decided_at']);
            if ($latestDecision && $latestDecision->decision === 'declined') {
                $decidedAt = CarbonImmutable::parse($latestDecision->decided_at, 'UTC');
                $reconfirmed = $willingnessEvent && $willingnessEvent->willing
                    && CarbonImmutable::parse($willingnessEvent->confirmed_at, 'UTC')->gt($decidedAt);
                if (!$reconfirmed) {
                    $lastDecision = 'declined';
                }
            }
        }

        $profile = $user->memberProfile;
        $profileEligible = !$profile || ($profile->archived_at === null && $profile->membershipStatus?->code === 'unclassified');
        $canExpressInterest = !$enrollment
            && ($visitor === null || $visitor->archived_at === null)
            && $user->is_active
            && $user->email_verified_at !== null
            && $user->activation_pending_at === null
            && $profileEligible;

        $attendanceSummary = ['total_visits' => 0, 'latest' => null];
        if ($activeVisitor) {
            $identityId = $activeVisitor->attendanceIdentity()->value('id');
            if ($identityId) {
                $visitsQuery = AttendanceRecord::query()
                    ->where('attendance_identity_id', $identityId)
                    ->where('checked_in_at', '<=', now())
                    ->whereHas('session');
                $totalVisits = (clone $visitsQuery)->count();
                $latestVisit = (clone $visitsQuery)
                    ->with('session:id,title,started_at')
                    ->latest('checked_in_at')
                    ->orderByDesc('id')
                    ->first();
                $attendanceSummary = [
                    'total_visits' => $totalVisits,
                    'latest' => $latestVisit ? [
                        'id' => $latestVisit->id,
                        'service' => $latestVisit->session->title,
                        'started_at' => $latestVisit->session->started_at,
                        'checked_in_at' => $latestVisit->checked_in_at,
                    ] : null,
                ];
            }
        }

        return [
            'admin' => false,
            'guest' => true,
            'timezone' => $monitor->timezone,
            'name' => $user->name,
            'links' => $this->links($user),
            'attendance' => $attendanceSummary,
            'membership_journey' => [
                'can_express_interest' => $canExpressInterest,
                'willingness' => $willingness,
                'process_stages' => $processStages,
                'enrollment' => $enrollmentData,
                'last_decision' => $lastDecision,
            ],
        ];
    }

    private function links(User $user)
    {
        $links = Operation::where('purpose','link')->where('account_id',$user->id)->whereIn('status',['requested','confirmed'])
            ->where('expires_at','>',now())->whereIn('visitor_profile_id', VisitorProfile::whereNull('archived_at')->whereNull('user_id')->select('id'))
            ->orderByDesc('id')->get(['id','status','visitor_profile_id']);
        $names = VisitorProfile::whereIn('id',$links->pluck('visitor_profile_id'))->pluck('name','id');
        return $links->map(fn ($l) => ['id'=>$l->id,'status'=>$l->status,'name'=>$names->get($l->visitor_profile_id)]);
    }

    private function sunday(string $zone): array
    {
        $latest = AttendanceSession::where('started_at','<=',now())->latest('started_at')->orderByDesc('id')
            ->select(['id','started_at'])->lazy(100)->first(fn ($s) => $s->started_at->copy()->timezone($zone)->isSunday());
        if (!$latest) return [];
        $start = $latest->started_at->toImmutable()->timezone($zone)->startOfDay();
        return AttendanceSession::where('started_at','>=',$start->utc())->where('started_at','<',$start->addDay()->utc())
            ->where('started_at','<=',now())->withCount(['records as check_ins'=>fn ($q) => $q
                ->where(fn ($records) => $records->whereNotNull('checked_in_by')->orWhereNotNull('guest_first_name'))
                ->where('checked_in_at','<=',now())])
            ->orderBy('started_at')->get()->map(fn ($s) => $s->only('id','title','status','started_at','check_ins'))->all();
    }

    private function admin(User $u, MemberAttendanceMonitoring $monitor): array
    {
        $data = ['tasks'=>[], 'register'=>$u->can(Access::VISITORS) && $u->can(Access::VISITOR_CREATE),
            'directory'=>$u->can('members.view'),'manage_attendance'=>$u->can('attendance.sessions.view')];
        if ($data['manage_attendance'] && $u->can('attendance.reports.view')) $data['sunday'] = $this->sunday($monitor->timezone);
        if ($data['manage_attendance']) {
            $data['upcoming_events'] = AttendanceSession::query()->where('session_type', 'event')
                ->where('status', 'open')->where('started_at', '>=', now())
                ->orderBy('started_at')->orderBy('id')->limit(6)
                ->get(['id', 'title', 'venue', 'started_at']);
        }
        if ($data['directory']) {
            $counts = MemberProfile::whereNull('archived_at')->selectRaw('member_status_id, count(*) as total')->groupBy('member_status_id')->pluck('total','member_status_id');
            $data['statuses'] = MemberStatus::orderBy('name')->get()->map(fn ($s) => ['name'=>$s->name, 'count'=>(int)$counts->get($s->id,0)]);
            $data['total_members'] = (int) $counts->sum();
            $activeCodes = array_diff(config('member-follow-ups.recognized_active_statuses', []), ['unclassified']);
            $activeStatusIds = MemberStatus::whereIn('code', $activeCodes)->select('id');
            $activeMembers = MemberProfile::query()->whereNull('archived_at')->whereIn('member_status_id', $activeStatusIds)
                ->orderByRaw('date_joined IS NULL')->orderByDesc('date_joined')->orderByDesc('id')->limit(8)
                ->get(['id', 'first_name', 'last_name', 'date_joined', 'created_at']);
            $data['active_members_configured'] = count($activeCodes) > 0;
            $data['active_members'] = $activeMembers->map(fn ($member) => [
                'id' => $member->id,
                'name' => trim($member->first_name.' '.$member->last_name),
                'since' => $member->date_joined ?? $member->created_at,
            ]);
            $birthdayKeys = collect(range(0, 6))
                ->map(fn ($days) => $monitor->localNow->addDays($days))
                ->keyBy(fn ($day) => $day->format('m-d'));
            $birthdayExpression = match (DB::connection()->getDriverName()) {
                'mysql' => "DATE_FORMAT(date_of_birth, '%m-%d')",
                'pgsql' => "TO_CHAR(date_of_birth, 'MM-DD')",
                'sqlite' => "strftime('%m-%d', date_of_birth)",
                'sqlsrv' => "FORMAT(date_of_birth, 'MM-dd')",
                default => null,
            };
            if ($birthdayExpression !== null) {
                $keys = $birthdayKeys->keys()->all();
                $order = 'CASE '.$birthdayExpression;
                foreach ($keys as $index => $key) {
                    $order .= ' WHEN ? THEN '.$index;
                }
                $order .= ' ELSE '.count($keys).' END';
                $data['birthdays'] = MemberProfile::query()->whereNull('archived_at')
                    ->whereNotNull('date_of_birth')
                    ->whereIn(DB::raw($birthdayExpression), $keys)
                    ->orderByRaw($order, $keys)
                    ->limit(8)
                    ->get(['id', 'first_name', 'last_name', 'date_of_birth'])
                    ->map(fn ($member) => [
                        'id' => $member->id,
                        'name' => trim($member->first_name.' '.$member->last_name),
                        'next_birthday' => $birthdayKeys[$member->date_of_birth->format('m-d')]->toDateString(),
                    ]);
            }
        }
        if ($u->can(Access::VISITORS)) {
            $data['newcomers'] = VisitorProfile::query()->whereNull('archived_at')
                ->where('classification', 'newcomer')
                ->with('user:id,name')
                ->orderByRaw('COALESCE(registered_at, created_at) DESC')
                ->orderByDesc('id')
                ->limit(5)
                ->get(['id', 'user_id', 'name', 'registered_at', 'created_at'])
                ->map(fn ($visitor) => [
                    'id' => $visitor->id,
                    'name' => $visitor->displayName(),
                    'registered_at' => $visitor->registered_at ?? $visitor->created_at,
                ]);
        }
        if ($u->can(Access::VISITORS) || $u->can('attendance.visitors.register')) {
            $data['total_guests'] = VisitorProfile::whereNull('archived_at')->count();
        }
        $publishedAnnouncements = DB::table('announcements')->where('church_id', $u->church_id)
            ->where('is_active', true)->whereNotNull('published_at')->where('published_at', '<=', now());
        $data['total_announcements'] = (clone $publishedAnnouncements)->count();
        $announcements = $publishedAnnouncements->latest('published_at')->orderByDesc('id')->limit(3)
            ->get(['id', 'title', 'body', 'published_at']);
        $data['announcements'] = $announcements->map(fn ($announcement) => [
            'id' => $announcement->id,
            'title' => $announcement->title,
            'body' => Str::limit(strip_tags($announcement->body), 180),
            'published_at' => CarbonImmutable::parse($announcement->published_at)->toIso8601String(),
        ]);
        if ($u->can('ministries.interests.view')) {
            $data['total_serving_requests'] = MinistryInterest::query()->where('status', 'pending')->count();
        }
        if ($u->can(Access::REVIEW)) {
            $data['reviews'] = Enrollment::where('status','referred_for_review')->whereNull('closed_at')->count();
            $month = $monitor->localNow->startOfMonth();
            $data['approved_this_month'] = DB::table('membership_final_decisions as d')
                ->join('membership_process_enrollments as e', 'e.id', '=', 'd.enrollment_id')
                ->where('d.church_id', $u->church_id)->where('e.church_id', $u->church_id)
                ->where('d.decision', 'approved')->where('d.decided_at', '>=', $month->utc())
                ->where('d.decided_at', '<=', now())->distinct()->count('e.visitor_profile_id');
        }
        if ($u->can(FollowUpAccess::VIEW_DETAILS) || $u->can(FollowUpAccess::REVIEW)) {
            $open = FollowUpAccess::cases(MemberFollowUp::query(),$u)->whereNull('resolved_at');
            $items = (clone $open)->orderBy('due_at')->orderBy('id')->limit(3)->get();
            $members = MemberProfile::whereIn('id',$items->pluck('member_id'))->get()->keyBy('id');
            $staff = User::whereIn('id',$items->pluck('assigned_to'))->pluck('name','id');
            $data['follow'] = ['open'=>(clone $open)->count(),'first_contact'=>(clone $open)->doesntHave('attempts')->count(),
                'items'=>$items->map(fn ($c) => ['id'=>$c->id,'name'=>trim(($members[$c->member_id]->first_name ?? '').' '.($members[$c->member_id]->last_name ?? '')),
                    'last'=>$c->last_attended_at,'status'=>$c->status,'assigned'=>$staff->get($c->assigned_to)])];
            if ($u->can(FollowUpAccess::VIEW_STATUS) && $u->can(FollowUpAccess::MANAGE_ALL) && FollowUpAccess::canViewMembers($u)) {
                $due = $monitor->enrich(MemberProfile::query(), true);
                $data['follow']['eligible'] = $due->toBase()->count();
            }
            $data['assigned_follow'] = (clone $open)->where('assigned_to',$u->id)->orderBy('due_at')->orderBy('id')->get(['id','due_at','status']);
            foreach ($data['assigned_follow']->take(3) as $c) $data['tasks'][] = ['type'=>'Follow-up','id'=>$c->id,'status'=>$c->status];
        }
        if ($u->can(Access::VIEW) || $u->can(Access::REVIEW)) {
            $jobs = Enrollment::whereNull('closed_at')->where('assigned_to',$u->id);
            foreach (['Enrollment'=>false,'Review'=>true] as $type=>$review) {
                if (!$u->can($review ? Access::REVIEW : Access::VIEW)) continue;
                $batch = (clone $jobs)->where('status',$review ? '=' : '!=','referred_for_review')->oldest('enrolled_at')->limit(3)->get();
                foreach ($batch as $job) $data['tasks'][] = ['type'=>$type,'id'=>$job->id,'status'=>$job->status];
            }
        }
        if ($u->can(Access::VISITORS) && ($u->can(Access::LINK_ACCOUNT) || $u->can(Access::PROVISION_ACCOUNT))) {
            $actions = Operation::whereIn('visitor_profile_id',VisitorProfile::whereNull('archived_at')->select('id'))
                ->where(function ($q) use ($u) {
                    $q->whereRaw('1=0');
                    if ($u->can(Access::LINK_ACCOUNT)) $q->orWhere(fn ($s) => $s->where('purpose','link')->where('status','confirmed')->where('expires_at','>',now()));
                    if ($u->can(Access::PROVISION_ACCOUNT)) $q->orWhere(fn ($s) => $s->where('purpose','provision')->where('status','pending_activation')
                        ->whereIn('account_id',User::whereNotNull('activation_pending_at')->select('id'))
                        ->where(fn ($t) => $t->whereNull('challenge_expires_at')->orWhere('challenge_expires_at','<=',now())));
                })->oldest('id');
            $data['account_count'] = (clone $actions)->count();
            $rows = $actions->limit(3)->get(['id','visitor_profile_id','purpose']);
            $names = VisitorProfile::whereIn('id',$rows->pluck('visitor_profile_id'))->pluck('name','id');
            $data['accounts'] = $rows->map(fn ($a) => ['id'=>$a->id,'visitor'=>$a->visitor_profile_id,'name'=>$names->get($a->visitor_profile_id),'purpose'=>$a->purpose]);
        }
        return $data;
    }
}
