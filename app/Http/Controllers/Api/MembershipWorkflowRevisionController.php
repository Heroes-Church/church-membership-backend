<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MembershipWorkflowRevision as Revision;
use App\Services\MembershipEnrollmentService;
use App\Services\MembershipWorkflowRevisionService;
use App\Support\MembershipEnrollmentAccess as Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class MembershipWorkflowRevisionController extends Controller
{
    public function __construct(private readonly MembershipWorkflowRevisionService $revisions) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeRead($request);
        return $this->page(Revision::query()->latest('id')->paginate(15));
    }

    public function show(Request $request, int $revision): JsonResponse
    {
        $this->authorizeRead($request);
        return response()->json(['data' => $this->revisions->detail(Revision::query()->findOrFail($revision))]);
    }

    public function store(Request $request): JsonResponse
    {
        Access::authorize($request->user(), Access::CONFIGURE);
        $revision = $this->revisions->save($this->definition($request, false));

        return response()->json(['data' => $this->revisions->detail($revision)], 201);
    }

    public function update(Request $request, int $revision): JsonResponse
    {
        Access::authorize($request->user(), Access::CONFIGURE);
        $record = $this->revisions->save($this->definition($request, true), $revision);

        return response()->json(['data' => $this->revisions->detail($record)]);
    }

    public function validateDefinition(Request $request, int $revision): JsonResponse
    {
        $this->authorizeRead($request);
        $version = DB::transaction(function () use ($revision): int {
            $record = Revision::query()->lockForUpdate()->findOrFail($revision);
            $this->revisions->validateRevision($record);
            return $record->version;
        });
        return response()->json(['data' => ['valid' => true, 'version' => $version]]);
    }

    public function activate(Request $request, int $revision): JsonResponse
    {
        Access::authorize($request->user(), Access::ACTIVATE);
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'approval_reference' => ['required', 'string', 'max:255'],
        ]);
        $record = $this->revisions->activate($revision, $data);

        return response()->json(['data' => $this->revisions->detail($record)]);
    }

    public function history(Request $request, int $revision, MembershipEnrollmentService $workflow): JsonResponse
    {
        $this->authorizeRead($request);
        Revision::query()->findOrFail($revision);
        return $this->page($workflow->records('membership_workflow_revision_history')->where('revision_id', $revision)
            ->latest('id')->paginate(15)->through(function ($event) {
                $event->details = json_decode($event->details, true, 512, JSON_THROW_ON_ERROR);
                return $event;
            }));
    }

    private function authorizeRead(Request $request): void
    {
        $actor = $request->user();
        Access::authorize($actor);
        abort_unless($actor->can(Access::CONFIGURE) || $actor->can(Access::ACTIVATE), 403);
    }

    private function definition(Request $request, bool $updating): array
    {
        $code = ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_-]*$/D'];
        return $request->validate([
            'version' => $updating ? ['required', 'integer', 'min:0'] : ['missing'],
            'label' => ['required', 'string', 'max:100'],
            'active' => ['missing'], 'approved_at' => ['missing'], 'approved_by' => ['missing'], 'approval_reference' => ['missing'],
            'rules' => ['required', 'array:allows_pause,allows_withdrawal'],
            'rules.allows_pause' => ['required', 'boolean'],
            'rules.allows_withdrawal' => ['required', 'boolean'],
            'stages' => ['present', 'array', 'list', 'max:30'],
            'stages.*' => ['array:code,label,position,allows_referral,requirements'],
            'stages.*.code' => [...$code, 'distinct:strict'],
            'stages.*.label' => ['required', 'string', 'max:120'],
            'stages.*.position' => ['required', 'integer', 'between:1,1000', 'distinct'],
            'stages.*.allows_referral' => ['required', 'boolean'],
            'stages.*.requirements' => ['present', 'array', 'list', 'max:30'],
            'stages.*.requirements.*' => ['array:code,label,required,allows_exception'],
            'stages.*.requirements.*.code' => $code,
            'stages.*.requirements.*.label' => ['required', 'string', 'max:120'],
            'stages.*.requirements.*.required' => ['required', 'boolean'],
            'stages.*.requirements.*.allows_exception' => ['required', 'boolean'],
            'transitions' => ['present', 'array', 'list', 'max:150'],
            'transitions.*' => ['array:from,to'],
            'transitions.*.from' => $code, 'transitions.*.to' => $code,
        ]);
    }

    private function page(LengthAwarePaginator $page): JsonResponse
    {
        return response()->json([
            'data' => $page->items(),
            'links' => ['prev' => $page->previousPageUrl(), 'next' => $page->nextPageUrl()],
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }
}
