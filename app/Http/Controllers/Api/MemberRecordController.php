<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Member\ArchiveMemberRecordRequest;
use App\Http\Requests\Member\StoreMemberRecordRequest;
use App\Http\Requests\Member\UpdateMemberRecordRequest;
use App\Http\Resources\MemberRecordResource;
use App\Models\MemberProfile;
use App\Services\MemberAttendanceMonitoring;
use App\Services\MemberRecordService;
use App\Support\FollowUpAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class MemberRecordController extends Controller
{
    public function __construct(private readonly MemberRecordService $service) {}

    public function index(Request $request, MemberAttendanceMonitoring $monitoring): AnonymousResourceCollection
    {
        $relations = [
            'user',
            'familyGroup',
            'membershipStatus',
            'attendanceIdentity.activeCredential',
            'attendanceIdentity.latestCredential',
            'archivedBy',
            'restoredBy',
        ];
        $query = MemberProfile::query()
            ->with($relations)
            ->whereNull('archived_at')
            ->latest('id');

        if ($request->boolean('archived')) {
            abort_unless(
                $request->user()?->can('members.archive') || $request->user()?->can('members.restore'),
                403,
                'Archive information is restricted.'
            );
            $query = MemberProfile::query()
                ->with($relations)
                ->whereNotNull('archived_at')
                ->latest('archived_at');
        }

        if ($request->filled('include') && $request->input('include') === 'all') {
            abort_unless(
                $request->user()?->can('members.archive') || $request->user()?->can('members.restore'),
                403,
                'Archive information is restricted.'
            );
            $query = MemberProfile::query()
                ->with($relations)
                ->latest('id');
        }

        $filter = $request->validate([
            'include_follow_up' => ['sometimes', 'in:0,1'],
            'attendance_status' => ['sometimes', 'in:follow_up_due'],
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);
        $search = trim($filter['q'] ?? '');
        if ($search !== '') {
            $this->applySearch($query, $search);
        }
        if ($request->boolean('include_follow_up') || isset($filter['attendance_status'])) {
            $this->authorizeMonitoring($request);
            $monitoring->enrich($query, isset($filter['attendance_status']));
            $request->attributes->set(MemberAttendanceMonitoring::class, $monitoring);
        }

        return MemberRecordResource::collection($query->paginate(15)->withQueryString());
    }

    private function applySearch(Builder $query, string $search): void
    {
        // Treat SQL wildcard characters in a search as literal input.
        $pattern = fn (string $value): string => '%'.strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $terms = preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [$search];
        $id = preg_match('/^#?([0-9]{1,20})$/D', $search, $matches) ? $matches[1] : null;

        $query->where(function (Builder $matches) use ($pattern, $terms, $search, $id): void {
            $matches->where(function (Builder $name) use ($terms, $pattern): void {
                foreach ($terms as $term) {
                    $name->where(function (Builder $part) use ($pattern, $term): void {
                        $value = $pattern($term);
                        $part->whereRaw("LOWER(members.first_name) LIKE LOWER(?) ESCAPE '!'", [$value])
                            ->orWhereRaw("LOWER(members.middle_name) LIKE LOWER(?) ESCAPE '!'", [$value])
                            ->orWhereRaw("LOWER(members.last_name) LIKE LOWER(?) ESCAPE '!'", [$value]);
                    });
                }
            });

            $value = $pattern($search);
            $matches->orWhereRaw("LOWER(members.email) LIKE LOWER(?) ESCAPE '!'", [$value])
                ->orWhereRaw("LOWER(members.contact_number) LIKE LOWER(?) ESCAPE '!'", [$value])
                ->orWhereRaw("LOWER(members.city_municipality) LIKE LOWER(?) ESCAPE '!'", [$value])
                ->orWhere(function (Builder $linked) use ($value): void {
                    $linked->whereNull('members.email')->whereHas('user', fn (Builder $account) =>
                        $account->whereRaw("LOWER(users.email) LIKE LOWER(?) ESCAPE '!'", [$value])
                    );
                });

            if ($id !== null) {
                $matches->orWhere('members.id', $id);
            }
        });
    }

    public function store(StoreMemberRecordRequest $request): JsonResponse
    {
        $profile = $this->service->create($request->validated());

        return (new MemberRecordResource($profile))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, MemberProfile $memberProfile, MemberAttendanceMonitoring $monitoring): MemberRecordResource
    {
        if ($request->boolean('include_follow_up')) {
            $this->authorizeMonitoring($request);
            $memberProfile = $monitoring->enrich(MemberProfile::query())->findOrFail($memberProfile->id);
            $request->attributes->set(MemberAttendanceMonitoring::class, $monitoring);
        }

        return new MemberRecordResource($memberProfile->load([
            'user',
            'familyGroup',
            'membershipStatus',
            'attendanceIdentity.activeCredential',
            'attendanceIdentity.latestCredential',
            'archivedBy',
            'restoredBy',
        ]));
    }

    private function authorizeMonitoring(Request $request): void
    {
        FollowUpAccess::assertChurch($request->user());
        abort_unless($request->user()->can(FollowUpAccess::VIEW_STATUS), 403);
    }

    public function update(UpdateMemberRecordRequest $request, MemberProfile $memberProfile): MemberRecordResource
    {
        return new MemberRecordResource(
            $this->service->update($memberProfile, $request->validated())
        );
    }

    public function archive(ArchiveMemberRecordRequest $request, MemberProfile $memberProfile): MemberRecordResource
    {
        return new MemberRecordResource(
            $this->service->archive($memberProfile, $request->string('reason')->toString())
        );
    }

    public function restore(Request $request, MemberProfile $memberProfile): MemberRecordResource
    {
        return new MemberRecordResource(
            $this->service->restore($memberProfile)
        );
    }
}
