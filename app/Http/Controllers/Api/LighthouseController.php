<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CommunityGroup;
use App\Models\CommunityGroupJoinRequest;
use App\Models\CommunityGroupMember;
use App\Models\LighthouseGatheringRsvp;
use App\Models\MemberProfile;
use App\Support\AuditTrail;
use App\Support\CurrentChurch;
use App\Support\LighthouseAccess as Access;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class LighthouseController extends Controller
{
    private const ROLES = ['Member', 'Co-Leader', 'Leader'];

    public function index(Request $request): JsonResponse
    {
        Access::authorize($request->user(), Access::VIEW);
        $filters = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['active', 'inactive', 'all'])],
        ]);

        $status = $filters['status'] ?? 'active';
        $search = trim((string) ($filters['q'] ?? ''));

        $query = CommunityGroup::query()
            ->with('leader:id,first_name,middle_name,last_name')
            ->withCount([
                'activeMemberships as active_members_count',
                'pendingJoinRequests as pending_join_requests_count',
            ])
            ->orderBy('name');

        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        }

        if ($search !== '') {
            $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($match) use ($pattern): void {
                $match->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(area, '')) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(schedule, '')) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                    ->orWhereHas('leader', fn ($leader) => $leader
                        ->whereRaw("LOWER(first_name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(last_name) LIKE LOWER(?) ESCAPE '!'", [$pattern]));
            });
        }

        $page = $query->paginate(15)->withQueryString();
        $groupIds = $page->getCollection()->pluck('id')->all();
        $churchId = app(CurrentChurch::class)->id();

        $nextGatherings = $groupIds === [] ? collect() : DB::table('announcements as a')
            ->join('announcement_community_groups as acg', 'acg.announcement_id', '=', 'a.id')
            ->where('a.church_id', $churchId)
            ->where('a.is_active', true)
            ->whereIn('acg.community_group_id', $groupIds)
            ->whereNotNull('a.confirmed_gathering_at')
            ->where('a.confirmed_gathering_at', '>=', now())
            ->orderBy('a.confirmed_gathering_at')
            ->get(['acg.community_group_id', 'a.title', 'a.confirmed_gathering_at'])
            ->groupBy('community_group_id')
            ->map(fn ($items) => $items->first());

        $page->through(function (CommunityGroup $group) use ($nextGatherings): array {
            $next = $nextGatherings->get($group->id);
            return [
                'id' => $group->id,
                'name' => $group->name,
                'description' => $group->description,
                'schedule' => $group->schedule,
                'area' => $group->area,
                'is_active' => (bool) $group->is_active,
                'leader_member_id' => $group->leader_member_id,
                'leader_name' => $this->memberName($group->leader),
                'active_members_count' => (int) $group->active_members_count,
                'pending_join_requests_count' => (int) $group->pending_join_requests_count,
                'next_gathering' => $next ? [
                    'title' => $next->title,
                    'confirmed_gathering_at' => CarbonImmutable::parse($next->confirmed_gathering_at, config('app.timezone'))->toIso8601String(),
                ] : null,
            ];
        });

        $activeMemberIds = MemberProfile::query()->whereNull('archived_at')->pluck('id');
        $connectedMembers = $activeMemberIds->isEmpty() ? 0 : CommunityGroupMember::query()
            ->whereNull('left_at')
            ->whereIn('member_id', $activeMemberIds)
            ->distinct()
            ->count('member_id');

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'summary' => [
                'active_lighthouses' => CommunityGroup::query()->where('is_active', true)->count(),
                'connected_members' => $connectedMembers,
                'active_members' => $activeMemberIds->count(),
                'unassigned_members' => max(0, $activeMemberIds->count() - $connectedMembers),
                'pending_join_requests' => CommunityGroupJoinRequest::query()->where('status', 'pending')->count(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        Access::authorize($request->user(), Access::CREATE);
        $churchId = app(CurrentChurch::class)->id();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
            'schedule' => ['nullable', 'string', 'max:120'],
            'area' => ['nullable', 'string', 'max:120'],
            'leader_member_id' => [
                'nullable',
                'integer',
                Rule::exists('members', 'id')->where('church_id', $churchId)->whereNull('archived_at'),
            ],
        ]);

        $group = DB::transaction(function () use ($data): CommunityGroup {
            $group = CommunityGroup::query()->create([
                'name' => trim($data['name']),
                'description' => isset($data['description']) ? trim($data['description']) : null,
                'schedule' => isset($data['schedule']) ? trim($data['schedule']) : null,
                'area' => isset($data['area']) ? trim($data['area']) : null,
                'leader_member_id' => $data['leader_member_id'] ?? null,
                'is_active' => true,
            ]);

            if ($group->leader_member_id) {
                CommunityGroupMember::query()->create([
                    'community_group_id' => $group->id,
                    'member_id' => $group->leader_member_id,
                    'role' => 'Leader',
                    'joined_at' => now(),
                ]);
            }

            AuditTrail::record('lighthouse.created', $group, [], [
                'name' => $group->name,
                'leader_member_id' => $group->leader_member_id,
            ]);

            return $group;
        });

        return $this->show($request, $group->id, 201);
    }

    public function show(Request $request, int $lighthouse, int $status = 200): JsonResponse
    {
        Access::authorize($request->user(), Access::VIEW);
        $group = CommunityGroup::query()
            ->with('leader:id,first_name,middle_name,last_name')
            ->withCount([
                'activeMemberships as active_members_count',
                'pendingJoinRequests as pending_join_requests_count',
            ])
            ->findOrFail($lighthouse);

        $roster = null;
        $joinRequests = null;
        if ($request->user()->can(Access::MEMBERS_VIEW)) {
            $roster = CommunityGroupMember::query()
                ->where('community_group_id', $group->id)
                ->whereNull('left_at')
                ->with('memberProfile:id,first_name,middle_name,last_name,email,contact_number')
                ->orderByRaw("CASE role WHEN 'Leader' THEN 0 WHEN 'Co-Leader' THEN 1 ELSE 2 END")
                ->orderBy('id')
                ->get()
                ->map(fn (CommunityGroupMember $m) => [
                    'id' => $m->id,
                    'member_id' => $m->member_id,
                    'name' => $this->memberName($m->memberProfile),
                    'role' => $m->role,
                    'joined_at' => $m->joined_at?->toIso8601String(),
                ])
                ->values()
                ->all();

            $joinRequests = CommunityGroupJoinRequest::query()
                ->where('community_group_id', $group->id)
                ->with([
                    'memberProfile:id,first_name,middle_name,last_name',
                    'reviewer:id,name',
                ])
                ->orderByRaw("CASE status WHEN 'pending' THEN 0 ELSE 1 END")
                ->orderByDesc('created_at')
                ->limit(30)
                ->get()
                ->map(fn (CommunityGroupJoinRequest $r) => [
                    'id' => $r->id,
                    'member_id' => $r->member_id,
                    'member_name' => $this->memberName($r->memberProfile) ?? 'Member',
                    'status' => $r->status,
                    'notes' => $r->notes,
                    'review_notes' => $r->review_notes,
                    'reviewer_name' => $r->reviewer?->name,
                    'created_at' => $r->created_at?->toIso8601String(),
                    'reviewed_at' => $r->reviewed_at?->toIso8601String(),
                ])
                ->values()
                ->all();
        }

        $churchId = app(CurrentChurch::class)->id();
        $rawAnnouncements = DB::table('announcements as a')
            ->join('announcement_community_groups as acg', 'acg.announcement_id', '=', 'a.id')
            ->where('a.church_id', $churchId)
            ->where('a.is_active', true)
            ->where('acg.community_group_id', $group->id)
            ->orderByDesc('a.published_at')
            ->orderByDesc('a.id')
            ->limit(15)
            ->get(['a.id', 'a.title', 'a.body', 'a.published_at', 'a.confirmed_gathering_at']);

        $announcementIds = $rawAnnouncements->pluck('id')->all();
        $rsvpCounts = $announcementIds === []
            ? collect()
            : LighthouseGatheringRsvp::query()
                ->where('community_group_id', $group->id)
                ->whereIn('announcement_id', $announcementIds)
                ->get(['announcement_id', 'status'])
                ->groupBy('announcement_id');

        $announcements = $rawAnnouncements
            ->map(function ($a) use ($rsvpCounts): array {
                $rsvps = $rsvpCounts->get($a->id, collect());
                return [
                    'id' => $a->id,
                    'title' => $a->title,
                    'body' => $a->body,
                    'published_at' => $a->published_at ? CarbonImmutable::parse($a->published_at, config('app.timezone'))->toIso8601String() : null,
                    'confirmed_gathering_at' => $a->confirmed_gathering_at ? CarbonImmutable::parse($a->confirmed_gathering_at, config('app.timezone'))->toIso8601String() : null,
                    'rsvp_summary' => $a->confirmed_gathering_at ? [
                        'going' => $rsvps->where('status', 'going')->count(),
                        'cant_make_it' => $rsvps->where('status', 'cant_make_it')->count(),
                    ] : null,
                ];
            })
            ->values()
            ->all();

        $upcomingGathering = collect($announcements)
            ->filter(fn ($a) => $a['confirmed_gathering_at'] && CarbonImmutable::parse($a['confirmed_gathering_at'])->isFuture())
            ->sortBy('confirmed_gathering_at')
            ->first();

        return response()->json([
            'data' => [
                'id' => $group->id,
                'name' => $group->name,
                'description' => $group->description,
                'schedule' => $group->schedule,
                'area' => $group->area,
                'is_active' => (bool) $group->is_active,
                'leader_member_id' => $group->leader_member_id,
                'leader_name' => $this->memberName($group->leader),
                'active_members_count' => (int) $group->active_members_count,
                'pending_join_requests_count' => (int) $group->pending_join_requests_count,
                'roster' => $roster,
                'join_requests' => $joinRequests,
                'upcoming_gathering' => $upcomingGathering,
                'announcements' => $announcements,
            ],
        ], $status);
    }

    public function update(Request $request, int $lighthouse): JsonResponse
    {
        Access::authorize($request->user(), Access::UPDATE);
        $churchId = app(CurrentChurch::class)->id();

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'schedule' => ['sometimes', 'nullable', 'string', 'max:120'],
            'area' => ['sometimes', 'nullable', 'string', 'max:120'],
            'leader_member_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('members', 'id')->where('church_id', $churchId)->whereNull('archived_at'),
            ],
        ]);

        DB::transaction(function () use ($lighthouse, $data): void {
            $group = CommunityGroup::query()->lockForUpdate()->findOrFail($lighthouse);
            $before = $group->only(['name', 'schedule', 'area', 'leader_member_id']);

            foreach (['name', 'description', 'schedule', 'area'] as $field) {
                if (array_key_exists($field, $data)) {
                    $group->{$field} = $data[$field] !== null ? trim((string) $data[$field]) : null;
                }
            }
            if (array_key_exists('leader_member_id', $data)) {
                $group->leader_member_id = $data['leader_member_id'];
            }
            $group->save();

            if (array_key_exists('leader_member_id', $data) && $group->leader_member_id) {
                $existing = CommunityGroupMember::query()
                    ->where('community_group_id', $group->id)
                    ->where('member_id', $group->leader_member_id)
                    ->whereNull('left_at')
                    ->first();
                if ($existing) {
                    $existing->update(['role' => 'Leader']);
                } else {
                    CommunityGroupMember::query()->create([
                        'community_group_id' => $group->id,
                        'member_id' => $group->leader_member_id,
                        'role' => 'Leader',
                        'joined_at' => now(),
                    ]);
                }
            }

            AuditTrail::record(
                'lighthouse.updated',
                $group,
                $before,
                $group->only(['name', 'schedule', 'area', 'leader_member_id'])
            );
        });

        return $this->show($request, $lighthouse);
    }

    public function updateStatus(Request $request, int $lighthouse): JsonResponse
    {
        Access::authorize($request->user(), Access::DEACTIVATE);
        $data = $request->validate(['is_active' => ['required', 'boolean']]);

        DB::transaction(function () use ($lighthouse, $data): void {
            $group = CommunityGroup::query()->lockForUpdate()->findOrFail($lighthouse);
            $before = ['is_active' => (bool) $group->is_active];
            $group->is_active = (bool) $data['is_active'];
            $group->save();
            AuditTrail::record('lighthouse.status_changed', $group, $before, ['is_active' => (bool) $group->is_active]);
        });

        return $this->show($request, $lighthouse);
    }

    public function eligibleMembers(Request $request, int $lighthouse): JsonResponse
    {
        Access::authorize($request->user(), Access::MEMBERS_MANAGE);
        $group = CommunityGroup::query()->findOrFail($lighthouse);
        $search = trim((string) ($request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:100']])['q'] ?? ''));

        $existingIds = CommunityGroupMember::query()
            ->where('community_group_id', $group->id)
            ->whereNull('left_at')
            ->pluck('member_id');

        $query = MemberProfile::query()
            ->whereNull('archived_at')
            ->whereNotIn('id', $existingIds)
            ->orderBy('first_name')
            ->orderBy('last_name');

        if ($search !== '') {
            $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($match) use ($pattern): void {
                $match->whereRaw("LOWER(first_name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(last_name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(email, '')) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
            });
        }

        $members = $query->limit(25)->get(['id', 'first_name', 'middle_name', 'last_name'])
            ->map(fn (MemberProfile $m) => ['id' => $m->id, 'name' => $this->memberName($m)])
            ->values()
            ->all();

        return response()->json(['data' => $members]);
    }

    public function addMember(Request $request, int $lighthouse): JsonResponse
    {
        Access::authorize($request->user(), Access::MEMBERS_MANAGE);
        $churchId = app(CurrentChurch::class)->id();

        $data = $request->validate([
            'member_id' => [
                'required',
                'integer',
                Rule::exists('members', 'id')->where('church_id', $churchId),
            ],
            'role' => ['sometimes', Rule::in(self::ROLES)],
        ]);

        $membership = DB::transaction(function () use ($lighthouse, $data): CommunityGroupMember {
            $group = CommunityGroup::query()->lockForUpdate()->findOrFail($lighthouse);
            abort_unless($group->is_active, 409, 'Reactivate this Lighthouse before adding members.');

            $member = MemberProfile::query()->findOrFail($data['member_id']);
            abort_if($member->archived_at !== null, 409, 'Archived members cannot be added to a Lighthouse.');

            $duplicate = CommunityGroupMember::query()
                ->where('community_group_id', $group->id)
                ->where('member_id', $member->id)
                ->whereNull('left_at')
                ->exists();
            abort_if($duplicate, 409, 'This member is already in this Lighthouse.');

            $role = $data['role'] ?? 'Member';
            $membership = CommunityGroupMember::query()->create([
                'community_group_id' => $group->id,
                'member_id' => $member->id,
                'role' => $role,
                'joined_at' => now(),
            ]);

            if ($role === 'Leader') {
                $group->update(['leader_member_id' => $member->id]);
            }

            AuditTrail::record('lighthouse.member_added', $membership, [], [
                'community_group_id' => $group->id,
                'member_id' => $member->id,
                'role' => $role,
            ]);

            return $membership;
        });

        return response()->json(['data' => $membership], 201);
    }

    public function updateMember(Request $request, int $lighthouse, int $membership): JsonResponse
    {
        Access::authorize($request->user(), Access::MEMBERS_MANAGE);
        $data = $request->validate(['role' => ['required', Rule::in(self::ROLES)]]);

        $record = DB::transaction(function () use ($lighthouse, $membership, $data): CommunityGroupMember {
            $group = CommunityGroup::query()->lockForUpdate()->findOrFail($lighthouse);
            $record = CommunityGroupMember::query()
                ->where('community_group_id', $group->id)
                ->whereNull('left_at')
                ->lockForUpdate()
                ->findOrFail($membership);

            $before = ['role' => $record->role];
            $record->role = $data['role'];
            $record->save();

            if ($data['role'] === 'Leader') {
                $group->update(['leader_member_id' => $record->member_id]);
            } elseif ((int) $group->leader_member_id === (int) $record->member_id && $data['role'] !== 'Leader') {
                $group->update(['leader_member_id' => null]);
            }

            AuditTrail::record('lighthouse.member_updated', $record, $before, ['role' => $record->role]);

            return $record;
        });

        return response()->json(['data' => $record]);
    }

    public function removeMember(Request $request, int $lighthouse, int $membership): JsonResponse
    {
        Access::authorize($request->user(), Access::MEMBERS_MANAGE);

        DB::transaction(function () use ($lighthouse, $membership): void {
            $group = CommunityGroup::query()->lockForUpdate()->findOrFail($lighthouse);
            $record = CommunityGroupMember::query()
                ->where('community_group_id', $group->id)
                ->whereNull('left_at')
                ->lockForUpdate()
                ->findOrFail($membership);

            $record->left_at = now();
            $record->save();

            if ((int) $group->leader_member_id === (int) $record->member_id) {
                $group->update(['leader_member_id' => null]);
            }

            AuditTrail::record('lighthouse.member_removed', $record, ['left_at' => null], [
                'left_at' => $record->left_at->toIso8601String(),
            ]);
        });

        return response()->json(['message' => 'Member removed from Lighthouse.']);
    }

    public function storeAnnouncement(Request $request, int $lighthouse): JsonResponse
    {
        Access::authorize($request->user(), Access::ANNOUNCEMENTS_MANAGE);
        $group = CommunityGroup::query()->findOrFail($lighthouse);
        abort_unless($group->is_active, 409, 'Reactivate this Lighthouse before posting announcements.');

        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:2000'],
            'confirmed_gathering_at' => ['nullable', 'date'],
        ]);

        $churchId = app(CurrentChurch::class)->id();
        $gatheringAt = ! empty($data['confirmed_gathering_at'])
            ? CarbonImmutable::parse($data['confirmed_gathering_at'], config('member-follow-ups.timezone'))->utc()
            : null;

        $id = DB::transaction(function () use ($churchId, $request, $group, $data, $gatheringAt): int {
            $announcementId = DB::table('announcements')->insertGetId([
                'church_id' => $churchId,
                'created_by' => $request->user()->id,
                'title' => trim($data['title']),
                'body' => trim($data['body']),
                'is_active' => true,
                'published_at' => now(),
                'confirmed_gathering_at' => $gatheringAt,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('announcement_community_groups')->insert([
                'announcement_id' => $announcementId,
                'community_group_id' => $group->id,
            ]);

            AuditTrail::record('lighthouse.announcement_published', $group, [], [
                'announcement_id' => $announcementId,
                'has_gathering' => $gatheringAt !== null,
            ]);

            return $announcementId;
        });

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function reviewJoinRequest(Request $request, int $lighthouse, int $joinRequest): JsonResponse
    {
        Access::authorize($request->user(), Access::MEMBERS_MANAGE);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'decline'])],
            'review_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $record = DB::transaction(function () use ($request, $lighthouse, $joinRequest, $data): CommunityGroupJoinRequest {
            $group = CommunityGroup::query()->lockForUpdate()->findOrFail($lighthouse);
            $record = CommunityGroupJoinRequest::query()
                ->where('community_group_id', $group->id)
                ->lockForUpdate()
                ->findOrFail($joinRequest);

            abort_unless($record->status === 'pending', 409, 'This join request has already been processed.');

            $notes = isset($data['review_notes']) && trim((string) $data['review_notes']) !== ''
                ? trim((string) $data['review_notes'])
                : null;

            if ($data['decision'] === 'approve') {
                abort_unless($group->is_active, 409, 'Reactivate this Lighthouse before approving join requests.');
                $member = MemberProfile::query()->findOrFail($record->member_id);
                abort_if($member->archived_at !== null, 409, 'Archived members cannot be added to a Lighthouse.');

                $alreadyMember = CommunityGroupMember::query()
                    ->where('community_group_id', $group->id)
                    ->where('member_id', $member->id)
                    ->whereNull('left_at')
                    ->exists();

                if (! $alreadyMember) {
                    CommunityGroupMember::query()->create([
                        'community_group_id' => $group->id,
                        'member_id' => $member->id,
                        'role' => 'Member',
                        'joined_at' => now(),
                    ]);
                }

                $record->status = 'approved';
            } else {
                $record->status = 'declined';
            }

            $record->reviewed_by = $request->user()->id;
            $record->reviewed_at = now();
            $record->review_notes = $notes;
            $record->save();

            AuditTrail::record('lighthouse.join_request_reviewed', $record, ['status' => 'pending'], [
                'status' => $record->status,
                'community_group_id' => $group->id,
                'member_id' => $record->member_id,
            ]);

            return $record;
        });

        return response()->json([
            'data' => [
                'id' => $record->id,
                'status' => $record->status,
                'review_notes' => $record->review_notes,
                'reviewed_at' => $record->reviewed_at?->toIso8601String(),
            ],
        ]);
    }

    public function submitRsvp(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless((int) $user->church_id === app(CurrentChurch::class)->id(), 404);

        $data = $request->validate([
            'gathering_id' => ['required', 'integer'],
            'status' => ['required', Rule::in(['going', 'cant_make_it'])],
        ]);

        $profile = $user->memberProfile()->whereNull('archived_at')->first();
        abort_unless($profile !== null, 409, 'Only active members can RSVP to a Lighthouse gathering.');

        $churchId = app(CurrentChurch::class)->id();
        $memberGroupIds = CommunityGroupMember::query()
            ->where('member_id', $profile->id)
            ->whereNull('left_at')
            ->pluck('community_group_id');

        $target = DB::table('announcements as a')
            ->join('announcement_community_groups as acg', 'acg.announcement_id', '=', 'a.id')
            ->join('community_groups as cg', 'cg.id', '=', 'acg.community_group_id')
            ->where('a.id', $data['gathering_id'])
            ->where('a.church_id', $churchId)
            ->where('a.is_active', true)
            ->whereNotNull('a.confirmed_gathering_at')
            ->where('cg.is_active', true)
            ->whereIn('acg.community_group_id', $memberGroupIds)
            ->first(['a.id as announcement_id', 'acg.community_group_id']);

        abort_unless($target !== null, 404, 'Gathering not found for your Lighthouse.');

        $rsvp = LighthouseGatheringRsvp::query()->updateOrCreate(
            [
                'announcement_id' => $target->announcement_id,
                'member_id' => $profile->id,
            ],
            [
                'church_id' => $churchId,
                'community_group_id' => $target->community_group_id,
                'status' => $data['status'],
                'responded_at' => now(),
            ]
        );

        AuditTrail::record('lighthouse.rsvp_submitted', $rsvp, [], [
            'announcement_id' => $target->announcement_id,
            'community_group_id' => $target->community_group_id,
            'status' => $rsvp->status,
        ]);

        return response()->json([
            'gathering_id' => (int) $target->announcement_id,
            'status' => $rsvp->status,
        ]);
    }

    public function storeJoinRequest(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless((int) $user->church_id === app(CurrentChurch::class)->id(), 404);

        $churchId = app(CurrentChurch::class)->id();
        $data = $request->validate([
            'community_group_id' => [
                'required',
                'integer',
                Rule::exists('community_groups', 'id')->where('church_id', $churchId),
            ],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $profile = $user->memberProfile()->whereNull('archived_at')->first();
        abort_unless($profile !== null, 409, 'Only active members can request to join a Lighthouse.');

        $result = DB::transaction(function () use ($profile, $data): array {
            $group = CommunityGroup::query()->lockForUpdate()->findOrFail($data['community_group_id']);
            abort_unless($group->is_active, 409, 'This Lighthouse is not currently accepting requests.');

            $alreadyMember = CommunityGroupMember::query()
                ->where('community_group_id', $group->id)
                ->where('member_id', $profile->id)
                ->whereNull('left_at')
                ->exists();
            abort_if($alreadyMember, 409, 'You are already a member of this Lighthouse.');

            $pendingExists = CommunityGroupJoinRequest::query()
                ->where('community_group_id', $group->id)
                ->where('member_id', $profile->id)
                ->where('status', 'pending')
                ->exists();
            abort_if($pendingExists, 409, 'You already have a pending join request for this Lighthouse.');

            $joinRequest = CommunityGroupJoinRequest::query()->create([
                'community_group_id' => $group->id,
                'member_id' => $profile->id,
                'status' => 'pending',
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
            ]);

            AuditTrail::record('lighthouse.join_request_created', $joinRequest, [], [
                'community_group_id' => $group->id,
                'member_id' => $profile->id,
            ]);

            return [$joinRequest, $group];
        });

        [$joinRequest, $group] = $result;

        return response()->json([
            'data' => [
                'id' => $joinRequest->id,
                'community_group_id' => $group->id,
                'group_name' => $group->name,
                'status' => $joinRequest->status,
                'notes' => $joinRequest->notes,
                'created_at' => $joinRequest->created_at?->toIso8601String(),
            ],
        ], 201);
    }

    public function withdrawJoinRequest(Request $request, int $joinRequest): JsonResponse
    {
        $user = $request->user();
        abort_unless((int) $user->church_id === app(CurrentChurch::class)->id(), 404);

        $profile = $user->memberProfile()->whereNull('archived_at')->first();
        abort_unless($profile !== null, 404);

        $record = DB::transaction(function () use ($profile, $joinRequest): CommunityGroupJoinRequest {
            $record = CommunityGroupJoinRequest::query()
                ->where('member_id', $profile->id)
                ->lockForUpdate()
                ->findOrFail($joinRequest);

            abort_unless($record->status === 'pending', 409, 'Only pending join requests can be withdrawn.');

            $record->status = 'withdrawn';
            $record->save();

            AuditTrail::record('lighthouse.join_request_withdrawn', $record, ['status' => 'pending'], [
                'status' => 'withdrawn',
            ]);

            return $record;
        });

        return response()->json([
            'data' => [
                'id' => $record->id,
                'status' => $record->status,
            ],
        ]);
    }

    public function myLighthouse(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless((int) $user->church_id === app(CurrentChurch::class)->id(), 404);

        $churchId = app(CurrentChurch::class)->id();
        $profile = $user->memberProfile()->whereNull('archived_at')->first();

        $groups = collect();
        if ($profile) {
            $groupIds = CommunityGroupMember::query()
                ->where('member_id', $profile->id)
                ->whereNull('left_at')
                ->pluck('community_group_id');

            if ($groupIds->isNotEmpty()) {
                $groups = CommunityGroup::query()
                    ->whereIn('id', $groupIds)
                    ->where('is_active', true)
                    ->with('leader:id,first_name,middle_name,last_name')
                    ->orderBy('name')
                    ->get();
            }
        }

        $primary = $groups->first();
        $roster = [];
        $announcements = [];
        $gathering = null;

        if ($primary) {
            // Privacy-safe first-name-only roster (never expose emails, phones, or addresses)
            $roster = CommunityGroupMember::query()
                ->where('community_group_id', $primary->id)
                ->whereNull('left_at')
                ->with('memberProfile:id,first_name')
                ->orderBy('id')
                ->get()
                ->map(fn (CommunityGroupMember $m) => [
                    'id' => $m->member_id,
                    'first_name' => $m->memberProfile?->first_name ?? 'Member',
                ])
                ->values()
                ->all();

            $rows = DB::table('announcements as a')
                ->join('announcement_community_groups as acg', 'acg.announcement_id', '=', 'a.id')
                ->where('a.church_id', $churchId)
                ->where('a.is_active', true)
                ->where('a.published_at', '<=', now())
                ->where('acg.community_group_id', $primary->id)
                ->orderByDesc('a.published_at')
                ->limit(10)
                ->get(['a.id', 'a.title', 'a.body', 'a.published_at', 'a.confirmed_gathering_at']);

            $announcements = $rows->map(fn ($a) => [
                'id' => $a->id,
                'title' => $a->title,
                'body' => $a->body,
                'published_at' => CarbonImmutable::parse($a->published_at, config('app.timezone'))->toIso8601String(),
            ])->values()->all();

            $next = $rows
                ->filter(fn ($a) => $a->confirmed_gathering_at && CarbonImmutable::parse($a->confirmed_gathering_at, config('app.timezone'))->isFuture())
                ->sortBy('confirmed_gathering_at')
                ->first();

            if ($next) {
                $gathering = [
                    'id' => $next->id,
                    'title' => $next->title,
                    'confirmed_gathering_at' => CarbonImmutable::parse($next->confirmed_gathering_at, config('app.timezone'))->toIso8601String(),
                ];
            }
        }

        $rsvpStatus = null;
        if ($primary && $gathering && $profile) {
            $rsvpStatus = LighthouseGatheringRsvp::query()
                ->where('announcement_id', $gathering['id'])
                ->where('member_id', $profile->id)
                ->value('status');
        }

        $joinRequests = $profile
            ? CommunityGroupJoinRequest::query()
                ->where('member_id', $profile->id)
                ->with('group:id,name')
                ->orderByDesc('created_at')
                ->limit(15)
                ->get()
                ->map(fn (CommunityGroupJoinRequest $r) => [
                    'id' => $r->id,
                    'community_group_id' => $r->community_group_id,
                    'group_name' => $r->group?->name ?? 'Lighthouse',
                    'status' => $r->status,
                    'created_at' => $r->created_at?->toIso8601String(),
                ])
                ->values()
                ->all()
            : [];

        $pendingJoinRequestGroupIds = collect($joinRequests)
            ->where('status', 'pending')
            ->pluck('community_group_id')
            ->values()
            ->all();

        $availableGroups = $groups->isEmpty()
            ? CommunityGroup::query()
                ->where('is_active', true)
                ->with('leader:id,first_name,middle_name,last_name')
                ->orderBy('name')
                ->get()
                ->map(fn (CommunityGroup $g) => [
                    'id' => $g->id,
                    'name' => $g->name,
                    'description' => $g->description,
                    'schedule' => $g->schedule,
                    'area' => $g->area,
                    'leader_name' => $this->memberName($g->leader),
                ])
                ->values()
                ->all()
            : [];

        return response()->json([
            'groups' => $groups->map(fn (CommunityGroup $g) => [
                'id' => $g->id,
                'name' => $g->name,
                'description' => $g->description,
                'schedule' => $g->schedule,
                'area' => $g->area,
                'leader_name' => $this->memberName($g->leader),
            ])->values()->all(),
            'gathering' => $gathering,
            'announcements' => $announcements,
            'roster' => $roster,
            'rsvp' => $rsvpStatus,
            'join_requests' => $joinRequests,
            'pending_join_request_group_ids' => $pendingJoinRequestGroupIds,
            'available_groups' => $availableGroups,
            'timezone' => config('member-follow-ups.timezone', 'Asia/Manila'),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function memberName(?MemberProfile $member): ?string
    {
        if (! $member) {
            return null;
        }
        $full = trim(implode(' ', array_filter([$member->first_name, $member->middle_name, $member->last_name])));
        return $full !== '' ? $full : null;
    }
}
