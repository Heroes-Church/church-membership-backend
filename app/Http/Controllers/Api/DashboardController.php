<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{AttendanceRecord, AttendanceSession, MemberFollowUp, MemberProfile, MemberStatus, MembershipProcessEnrollment as Enrollment, User, VisitorIdentityOperation as Operation, VisitorProfile};
use App\Services\{AttendanceIdentityService, MemberAttendanceMonitoring, MembershipEnrollmentService};
use App\Support\{FollowUpAccess, MembershipEnrollmentAccess as Access};
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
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

        return [
            'admin' => false,
            'guest' => true,
            'timezone' => $monitor->timezone,
            'name' => $user->name,
            'links' => $this->links($user),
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
            ->where('started_at','<=',now())->withCount(['records as check_ins'=>fn ($q) => $q->whereNotNull('checked_in_by')->where('checked_in_at','<=',now())])
            ->orderBy('started_at')->get()->map(fn ($s) => $s->only('id','title','status','started_at','check_ins'))->all();
    }

    private function admin(User $u, MemberAttendanceMonitoring $monitor): array
    {
        $data = ['tasks'=>[], 'register'=>$u->can(Access::VISITORS) && $u->can(Access::VISITOR_CREATE),
            'directory'=>$u->can('members.view'),'manage_attendance'=>$u->can('attendance.sessions.view')];
        if ($data['manage_attendance'] && $u->can('attendance.reports.view')) $data['sunday'] = $this->sunday($monitor->timezone);
        if ($data['directory']) {
            $counts = MemberProfile::whereNull('archived_at')->selectRaw('member_status_id, count(*) as total')->groupBy('member_status_id')->pluck('total','member_status_id');
            $data['statuses'] = MemberStatus::orderBy('name')->get()->map(fn ($s) => ['name'=>$s->name, 'count'=>(int)$counts->get($s->id,0)]);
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
