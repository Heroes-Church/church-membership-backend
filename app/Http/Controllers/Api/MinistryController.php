<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ministry\InterestRequest;
use App\Http\Requests\Ministry\MinistryRequest;
use App\Http\Requests\Ministry\ParticipationRequest;
use App\Http\Resources\MinistryRecordResource;
use App\Http\Resources\MinistryResource;
use App\Models\Ministry;
use App\Services\MinistryService;
use App\Support\MinistryAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class MinistryController extends Controller
{
    public function __construct(private readonly MinistryService $service) {}

    public function index(Request $request)
    {
        $filters = $this->filters($request, ['all', 'active', 'inactive']);
        $query = Ministry::query();
        if (!MinistryAccess::churchWide($request->user(), 'ministries.view')) {
            $query->whereIn('ministries.id', MinistryAccess::scopedMinistries($request->user(), 'ministries.view'));
        }
        $summary = (clone $query)->toBase()
            ->selectRaw('COUNT(*) AS total, COUNT(CASE WHEN is_active THEN 1 END) AS active')
            ->first();
        match ($filters['status'] ?? 'all') {
            'active' => $query->active(),
            'inactive' => $query->inactive(),
            default => null,
        };
        if ($pattern = $this->pattern($filters['q'] ?? '')) {
            $query->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
        }
        return MinistryResource::collection($query->withCount($this->counts())->orderBy('name')->orderBy('id')->paginate($filters['per_page'] ?? 15)->withQueryString())
            ->additional([
                'capabilities' => ['ministries.create' => Gate::allows('access', [Ministry::class, 'ministries.create'])],
                'summary' => ['total' => (int) $summary->total, 'active' => (int) $summary->active],
            ]);
    }

    public function show(int $ministry): MinistryResource
    {
        $capabilities = [];
        foreach (array_keys(MinistryAccess::LABELS) as $ability) {
            $capabilities[$ability] = Gate::allows('access', [Ministry::class, $ability, $ministry]);
        }
        return (new MinistryResource(Ministry::query()->withCount($this->counts())->findOrFail($ministry)))
            ->additional(['capabilities' => $capabilities]);
    }

    public function eligibleMembers(Request $request, int $ministry)
    {
        abort_unless(MinistryAccess::schemaReady(), 403, 'Ministry Management is unavailable.');
        abort_unless(Gate::allows('access', [Ministry::class, 'ministries.members.assign', $ministry])
            || Gate::allows('access', [Ministry::class, 'ministries.interests.create', $ministry]), 403);
        abort_unless(Ministry::query()->findOrFail($ministry)->is_active, 409, 'This ministry is inactive.');
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:120']]);
        $query = MinistryAccess::eligibleProfiles();
        foreach (preg_split('/\s+/u', trim($data['q'])) as $term) {
            $pattern = $this->pattern($term);
            $query->where(fn (Builder $member) => $member
                ->whereRaw("LOWER(first_name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(last_name) LIKE LOWER(?) ESCAPE '!'", [$pattern]));
        }
        return ['data' => $query->orderBy('last_name')->orderBy('id')->limit(20)->get(['id', 'first_name', 'last_name'])];
    }

    public function store(MinistryRequest $request)
    {
        return (new MinistryResource($this->service->saveMinistry(null, $request->validated())->loadCount($this->counts())))
            ->response()->setStatusCode(201);
    }

    public function update(MinistryRequest $request, int $ministry): MinistryResource
    {
        return new MinistryResource($this->service->saveMinistry($ministry, $request->validated(), $request->routeIs('ministries.status'))
            ->loadCount($this->counts()));
    }

    public function members(Request $request, int $ministry)
    {
        $filters = $this->filters($request, ['all', 'active', 'ended']);
        $query = Ministry::findOrFail($ministry)->participations();
        match ($filters['status'] ?? 'all') {
            'active' => $query->active(),
            'ended' => $query->inactive(),
            default => null,
        };
        return $this->records($query, $filters);
    }

    public function assign(ParticipationRequest $request, int $ministry)
    {
        return (new MinistryRecordResource($this->service->assign($ministry, $request->validated())->load('memberProfile')))
            ->response()->setStatusCode(201);
    }

    public function updateAssignment(ParticipationRequest $request, int $ministry, int $assignment): MinistryRecordResource
    {
        return new MinistryRecordResource($this->service->editAssignment($ministry, $assignment, $request->validated())->load('memberProfile'));
    }

    public function endAssignment(int $ministry, int $assignment)
    {
        $this->service->editAssignment($ministry, $assignment, [], true);
        return response()->noContent();
    }

    public function interests(Request $request, int $ministry)
    {
        $filters = $this->filters($request, ['pending', 'accepted', 'declined', 'withdrawn']);
        $query = Ministry::findOrFail($ministry)->interests();
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        return $this->records($query, $filters);
    }

    public function createInterest(InterestRequest $request, int $ministry)
    {
        return (new MinistryRecordResource($this->service->saveInterest($ministry, null, $request->validated())->load('memberProfile')))
            ->response()->setStatusCode(201);
    }

    public function updateInterest(InterestRequest $request, int $ministry, int $interest): MinistryRecordResource
    {
        return new MinistryRecordResource($this->service->saveInterest($ministry, $interest, $request->validated())->load('memberProfile'));
    }

    private function counts(): array
    {
        return ['participations as active_participant_count' => fn (Builder $query) => $query->active()];
    }

    private function filters(Request $request, array $statuses): array
    {
        return $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'status' => ['sometimes', \Illuminate\Validation\Rule::in($statuses)],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);
    }

    private function records($query, array $filters)
    {
        foreach (preg_split('/\s+/u', trim($filters['q'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $term) {
            $pattern = $this->pattern($term);
            $query->whereHas('memberProfile', function (Builder $member) use ($pattern): void {
                $member->whereRaw("LOWER(first_name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(middle_name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(last_name) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
            });
        }
        return MinistryRecordResource::collection($query->with('memberProfile:id,first_name,middle_name,last_name')
            ->latest('id')->paginate($filters['per_page'] ?? 15)->withQueryString());
    }

    private function pattern(string $search): ?string
    {
        $search = trim($search);
        return $search === '' ? null : '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }
}
