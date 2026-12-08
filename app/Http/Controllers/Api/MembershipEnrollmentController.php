<?php

namespace App\Http\Controllers\Api;

use App\Models\VisitorIdentityOperation;

use App\Http\Controllers\Controller;
use App\Models\MembershipProcessEnrollment as Enrollment;
use App\Models\VisitorProfile;
use App\Services\MembershipEnrollmentService;
use App\Services\VisitorManagementService;
use App\Support\MembershipEnrollmentAccess as Access;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MembershipEnrollmentController extends Controller
{
    private const NOTE = ['nullable', 'string', 'max:500'];

    public function __construct(
        private readonly MembershipEnrollmentService $workflow,
        private readonly VisitorManagementService $visitors,
    ) {}

    public function visitors(Request $request): JsonResponse
    {
        Access::authorize($request->user(), Access::VISITORS);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'classification' => ['sometimes', Rule::in(VisitorProfile::CLASSIFICATIONS)],
            'enrollment' => ['sometimes', Rule::in(['any', 'enrolled', 'not_enrolled'])],
            'archived' => ['sometimes', 'boolean'],
        ]);
        $managed = Schema::hasColumn('visitor_profiles', 'archived_at');
        $query = VisitorProfile::query()->with(['user.memberProfile.membershipStatus', 'openEnrollment'])->latest('id');
        if ($request->boolean('archived')) {
            $this->authorizeArchived($request);
            abort_unless($managed, 409, 'Visitor archival is unavailable until its schema is installed.');
            $query->whereNotNull('archived_at');
        } elseif ($managed) {
            $query->whereNull('archived_at');
        }
        $classification = $filters['classification'] ?? null;
        if ($classification) {
            $query->where('classification', $classification);
        }
        match ($filters['enrollment'] ?? 'any') {
            'enrolled' => $query->has('openEnrollment'),
            'not_enrolled' => $query->doesntHave('openEnrollment'),
            default => null,
        };
        $search = trim($filters['q'] ?? '');
        if ($search !== '') {
            $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function (Builder $match) use ($request, $search, $pattern, $managed) {
                $this->matchVisitorField($match, 'name', $pattern, $managed);
                if ($request->user()->can(Access::CONTACT)) {
                    $this->matchVisitorField($match, 'contact_email', $pattern, $managed);
                    $this->matchVisitorField($match, 'contact_number', $pattern, $managed);
                }
                if (preg_match('/^[0-9]{1,20}$/D', $search)) {
                    $match->orWhere('visitor_profiles.id', $search);
                }
            });
        }

        $page = $query->paginate(15)->withQueryString();
        $revision = $this->workflow->activeRevision();
        $willingness = $this->workflow->records('visitor_willingness_events')
            ->whereIn('id', $page->getCollection()->pluck('willingness_event_id')->filter())
            ->get()->keyBy('id');
        $stages = $this->workflow->records('membership_process_stages')
            ->whereIn('id', $page->getCollection()->pluck('openEnrollment.current_stage_id')->filter())
            ->pluck('label', 'id');
        $page->through(fn (VisitorProfile $visitor) => $this->visitorData(
            $request, $visitor, $revision, $willingness->get($visitor->willingness_event_id),
            $stages->get($visitor->openEnrollment?->current_stage_id),
        ));

        return $this->page($page);
    }

    public function visitor(Request $request, int $visitor): JsonResponse
    {
        Access::authorize($request->user(), Access::VISITORS);
        return $this->visitorResponse($request, $visitor);
    }

    public function storeVisitor(Request $request): JsonResponse
    {
        Access::authorize($request->user(), Access::VISITORS, Access::VISITOR_CREATE);
        $data = $this->visitorFields($request, true);
        $key = validator(['idempotency_key' => $request->header('Idempotency-Key')], [
            'idempotency_key' => ['required', 'string', 'regex:/^[A-Za-z0-9._:-]{16,128}$/D'],
        ])->validate()['idempotency_key'];
        [$visitor, $created] = $this->visitors->create($key, $data);

        return $this->visitorResponse($request, $visitor->id, $created ? 201 : 200);
    }

    public function updateVisitor(Request $request, int $visitor): JsonResponse
    {
        Access::authorize($request->user(), Access::VISITORS, Access::VISITOR_UPDATE);
        $this->visitors->update($visitor, $this->visitorFields($request, false));

        return $this->visitorResponse($request, $visitor);
    }

    public function duplicateCandidates(Request $request): JsonResponse
    {
        Access::authorize($request->user(), Access::VISITORS, Access::VISITOR_CREATE);
        $data = $this->visitorFields($request, false);
        $criteria = array_filter($data, fn ($value) => $value !== null);
        if (!$criteria) {
            throw ValidationException::withMessages(['name' => 'Provide at least one name or contact value.']);
        }
        $query = VisitorProfile::query()->with('user:id,church_id,name')->whereNull('archived_at')
            ->where(function (Builder $matches) use ($criteria): void {
                foreach ($criteria as $field => $value) {
                    $this->matchVisitorField($matches, $field, strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']));
                }
            });

        return $this->page($query->latest('id')->paginate(15)->through(fn (VisitorProfile $visitor) => [
            'id' => $visitor->id, 'name' => $visitor->displayName(), 'classification' => $visitor->classification,
        ]));
    }

    public function archiveVisitor(Request $request, int $visitor): JsonResponse
    {
        return $this->changeVisitorArchive($request, $visitor, true);
    }

    public function restoreVisitor(Request $request, int $visitor): JsonResponse
    {
        return $this->changeVisitorArchive($request, $visitor, false);
    }

    private function changeVisitorArchive(Request $request, int $visitor, bool $archive): JsonResponse
    {
        Access::authorize($request->user(), Access::VISITORS, $archive ? Access::VISITOR_ARCHIVE : Access::VISITOR_RESTORE);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->visitors->setArchived($visitor, $archive, $data['reason']);

        return $this->visitorResponse($request, $visitor);
    }

    private function authorizeArchived(Request $request): void
    {
        abort_unless($request->user()->can(Access::VISITOR_ARCHIVE) || $request->user()->can(Access::VISITOR_RESTORE), 403);
    }

    private function visitorFields(Request $request, bool $create): array
    {
        $data = $request->validate([
            'name' => $create ? ['required', 'string', 'max:160'] : ['sometimes', 'required', 'string', 'max:160'],
            'contact_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'contact_number' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[0-9+(). -]+$/D'],
            'user_id' => ['missing'], 'email' => ['missing'], 'church_id' => ['missing'],
            'classification' => ['missing'], 'registered_by' => ['missing'], 'registered_at' => ['missing'],
        ]);
        if (array_key_exists('contact_email', $data) || array_key_exists('contact_number', $data)) {
            Access::authorize($request->user(), Access::CONTACT);
        }
        if (!$data) {
            throw ValidationException::withMessages(['name' => 'Provide at least one visitor field.']);
        }
        if (isset($data['contact_email'])) {
            $data['contact_email'] = strtolower($data['contact_email']);
        }

        return $data;
    }

    private function matchVisitorField(Builder $query, string $field, string $pattern, bool $managed = true): void
    {
        if ($managed) {
            $query->orWhereRaw("LOWER(visitor_profiles.$field) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
        }
        $query->orWhere(function (Builder $fallback) use ($field, $pattern, $managed): void {
            if ($managed) {
                $fallback->whereNull('visitor_profiles.'.$field);
                if ($field !== 'name') {
                    $fallback->where('visitor_profiles.'.$field.'_overridden', false);
                }
            }
            $fallback->whereHas('user', function (Builder $user) use ($field, $pattern): void {
                match ($field) {
                    'name' => $user->whereRaw("LOWER(users.name) LIKE LOWER(?) ESCAPE '!'", [$pattern]),
                    'contact_email' => $user->whereRaw("LOWER(users.email) LIKE LOWER(?) ESCAPE '!'", [$pattern]),
                    'contact_number' => $user->whereHas('memberProfile', fn (Builder $profile) =>
                        $profile->whereRaw("members.contact_number LIKE ? ESCAPE '!'", [$pattern])),
                };
            });
        });
    }

    public function classify(Request $request, int $visitor): JsonResponse
    {
        Access::authorize($request->user(), Access::VISITORS, Access::CLASSIFY);
        $data = $request->validate([
            'classification' => ['required', Rule::in(VisitorProfile::CLASSIFICATIONS)], 'reason' => self::NOTE,
        ]);
        $this->workflow->classify($visitor, $data);

        return $this->visitorResponse($request, $visitor);
    }

    public function willingness(Request $request, int $visitor): JsonResponse
    {
        Access::authorize($request->user(), Access::VISITORS, Access::CREATE);
        $data = $request->validate([
            'willing' => ['required', 'boolean'], 'confirmed_at' => ['required', 'date_format:Y-m-d\TH:i:sP'],
            'reason' => self::NOTE,
        ]);
        if (CarbonImmutable::parse($data['confirmed_at'])->isFuture()) {
            throw ValidationException::withMessages(['confirmed_at' => 'The confirmation cannot be in the future.']);
        }

        return $this->data($this->workflow->recordWillingness($visitor, $data), 201);
    }

    public function myWillingness(Request $request): JsonResponse
    {
        $user = $request->user();
        Access::authorize($user);
        $data = $request->validate([
            'willing' => ['required', 'boolean'],
            'note' => self::NOTE,
        ]);

        abort_unless(
            $user->is_active && $user->email_verified_at !== null && $user->activation_pending_at === null,
            409,
            'Your account is not eligible for membership enrollment.'
        );

        $profile = $user->memberProfile;
        abort_if(
            $profile && ($profile->archived_at !== null || $profile->membershipStatus?->code !== 'unclassified'),
            409,
            'Your account is already a member or not eligible for enrollment.'
        );

        $visitor = VisitorProfile::query()->where('user_id', $user->id)->first();
        if ($visitor) {
            abort_if($visitor->archived_at !== null, 409, 'Your visitor record is currently archived.');
        } else {
            abort_unless($user->hasRole('Guest', 'web'), 409, 'No visitor profile is associated with this account.');
            $visitor = VisitorProfile::recordRegistration($user, $user->email_verified_at ?? now());
        }

        abort_if($visitor->openEnrollment()->exists(), 409, 'You already have an active membership enrollment.');

        $event = $this->workflow->recordWillingness($visitor->id, [
            'willing' => $data['willing'],
            'confirmed_at' => now()->format('Y-m-d\TH:i:sP'),
            'reason' => $data['note'] ?? null,
        ]);

        return $this->data([
            'willing' => (bool) $event->willing,
            'confirmed_at' => $event->confirmed_at,
        ], 201);
    }

    public function enroll(Request $request, int $visitor): JsonResponse
    {
        Access::authorize($request->user(), Access::VISITORS, Access::CREATE);
        $data = $request->validate([
            'willingness_event_id' => ['required', 'integer', 'min:1'],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
        return $this->data($this->workflow->enroll($visitor, $data), 201);
    }

    public function board(Request $request): JsonResponse
    {
        Access::authorize($request->user(), Access::VIEW);
        $filter = $request->validate(['stage_id' => ['sometimes', 'integer', 'min:1']]);
        $query = Enrollment::query()->with('visitor.user:id,name,church_id')->whereNull('closed_at');
        $active = $this->workflow->activeRevision();
        $revisions = (clone $query)->distinct()->pluck('revision_id')->all();
        if ($active) {
            $revisions[] = $active->id;
        }
        $stages = $this->workflow->records('membership_process_stages')->whereIn('revision_id', $revisions)
            ->orderBy('revision_id')->orderBy('position')->get();
        $counts = (clone $query)->selectRaw('current_stage_id, COUNT(*) as total')->groupBy('current_stage_id')
            ->pluck('total', 'current_stage_id');
        $stages->each(fn ($stage) => $stage->enrollment_count = (int) $counts->get($stage->id, 0));
        if (isset($filter['stage_id'])) {
            $query->where('current_stage_id', $filter['stage_id']);
        }

        return $this->page($query->latest('id')->paginate(15)->withQueryString()->through(fn (Enrollment $enrollment) => [
            ...$enrollment->toArray(), 'visitor' => [
                'id' => $enrollment->visitor->id, 'name' => $enrollment->visitor->displayName(),
            ],
        ]), ['active_revision_id' => $active?->id, 'stages' => $stages]);
    }

    public function show(Request $request, int $enrollment): JsonResponse
    {
        $actor = $request->user();
        Access::authorize($actor);
        abort_unless($actor->can(Access::VIEW) || $actor->can(Access::REVIEW), 403);
        $query = Enrollment::query()->with(['visitor.user:id,name,church_id', 'visitor.user.memberProfile:id,user_id,first_name,last_name']);
        if (!$actor->can(Access::VIEW)) {
            $query->where('status', 'referred_for_review');
        }
        $record = $query->findOrFail($enrollment);
        $requirements = $this->workflow->requirements($record);
        $finalDecision = $this->workflow->records('membership_final_decisions')
            ->where('enrollment_id', $record->id)
            ->first(['decision', 'decided_by', 'decided_at']);

        $payload = [
            ...$record->toArray(),
            'visitor' => ['id' => $record->visitor->id, 'name' => $record->visitor->displayName()],
            'stages' => $this->workflow->stages($record->revision_id)->get(),
            'requirements' => $requirements,
            'available_actions' => (object) $this->workflow->availableActions($record, $actor, $requirements),
            'final_decision' => $finalDecision ? [
                'decision' => $finalDecision->decision,
                'decided_by' => $finalDecision->decided_by,
                'decided_at' => $finalDecision->decided_at,
            ] : null,
        ];

        if ($record->status === 'referred_for_review') {
            $profile = $record->visitor->user?->memberProfile;
            $suggestedFirstName = $profile?->first_name ?? '';
            $suggestedLastName = $profile?->last_name ?? '';
            if (!$profile) {
                $displayName = trim((string) ($record->visitor->displayName() ?? ''));
                if ($displayName !== '') {
                    $parts = preg_split('/\s+/', $displayName, 2);
                    $suggestedFirstName = $parts[0] ?? '';
                    $suggestedLastName = $parts[1] ?? '';
                }
            }
            $payload['applicant_profile'] = [
                'exists' => (bool) $profile,
                'suggested_first_name' => $suggestedFirstName,
                'suggested_last_name' => $suggestedLastName,
            ];
        }

        return $this->data($payload);
    }

    public function history(Request $request, int $enrollment): JsonResponse
    {
        Access::authorize($request->user(), Access::VIEW);
        Enrollment::query()->findOrFail($enrollment);
        $page = $this->workflow->records('membership_process_history')->where('enrollment_id', $enrollment)
            ->latest('id')->paginate(15)->withQueryString()->through(function ($event) {
                $event->changes = json_decode($event->changes, true, 512, JSON_THROW_ON_ERROR);
                return $event;
            });

        return $this->page($page);
    }

    public function assign(Request $request, int $enrollment): JsonResponse
    {
        Access::authorize($request->user(), Access::VIEW, Access::ASSIGN);
        $data = $request->validate([
            'assigned_to' => ['present', 'nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        return $this->data($this->workflow->assign($enrollment, $data));
    }

    public function verify(Request $request, int $enrollment): JsonResponse
    {
        Access::authorize($request->user(), Access::VIEW, Access::VERIFY);
        $data = $request->validate([
            'requirement_id' => ['required', 'integer', 'min:1'],
            'result' => ['required', Rule::in(['verified', 'not_met', 'exception'])],
            'note' => ['required_if:result,exception', ...self::NOTE],
        ]);

        return $this->data($this->workflow->verify($enrollment, $data), 201);
    }

    public function transition(Request $request, int $enrollment): JsonResponse
    {
        Access::authorize($request->user(), Access::VIEW, Access::PROGRESS);
        $data = $request->validate([
            'action' => ['required', Rule::in(['advance', 'pause', 'resume', 'withdraw'])],
            'expected_stage_id' => ['required', 'integer', 'min:1'],
            'next_stage_id' => ['required_if:action,advance', 'integer', 'min:1'],
            'reason' => ['required_if:action,withdraw', ...self::NOTE],
        ]);

        return $this->data($this->workflow->transition($enrollment, $data));
    }

    public function refer(Request $request, int $enrollment): JsonResponse
    {
        Access::authorize($request->user(), Access::VIEW, Access::REFER);
        $data = $request->validate([
            'expected_stage_id' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:500'],
        ]);

        return $this->data($this->workflow->transition($enrollment, [...$data, 'action' => 'refer']));
    }

    public function decide(Request $request, int $enrollment): JsonResponse
    {
        Access::authorize($request->user(), Access::REVIEW, Access::DECIDE);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'declined'])],
            'expected_stage_id' => ['required', 'integer', 'min:1'],
            'first_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'reason' => ['required_if:decision,declined', 'nullable', 'string', 'max:500'],
        ]);

        return $this->data($this->workflow->decide($enrollment, $data));
    }

    public function reviewQueue(Request $request): JsonResponse
    {
        Access::authorize($request->user(), Access::REVIEW);
        $page = Enrollment::query()->with(['visitor:id,name,user_id', 'visitor.user:id,name'])
            ->where('status', 'referred_for_review')->whereNull('closed_at')->latest('id')->paginate(15);
        $page->through(function (Enrollment $enrollment) {
            $enrollment->setAttribute('applicant_name', $enrollment->visitor?->displayName());
            return $enrollment->unsetRelation('visitor');
        });
        return $this->page($page);
    }

    private function visitorResponse(Request $request, int $id, int $status = 200): JsonResponse
    {
        $visitor = VisitorProfile::query()->with(['user.memberProfile.membershipStatus', 'openEnrollment'])->findOrFail($id);
        if ($visitor->archived_at !== null) {
            $this->authorizeArchived($request);
        }
        $willingness = $visitor->willingness_event_id
            ? $this->workflow->records('visitor_willingness_events')->find($visitor->willingness_event_id) : null;
        $stage = $visitor->openEnrollment
            ? $this->workflow->records('membership_process_stages')->where('id', $visitor->openEnrollment->current_stage_id)->value('label')
            : null;

        $data = $this->visitorData($request, $visitor, $this->workflow->activeRevision(), $willingness, $stage);
        $operation = VisitorIdentityOperation::query()->where('visitor_profile_id', $visitor->id)->latest('id')->first();
        $linked = $visitor->user;
        $pendingLink = $operation?->purpose === 'link' && in_array($operation->status, ['requested', 'confirmed'], true)
            && $operation->expires_at->isFuture();
        $data['account_status'] = match (true) {
            $linked && $operation?->status === 'pending_activation' => 'pending_activation',
            $linked && $linked->activation_pending_at && $operation?->status === 'cancelled' => 'activation_cancelled',
            $linked && $linked->is_active && $linked->email_verified_at && !$linked->activation_pending_at => 'active_account',
            $linked !== null => 'disabled_account',
            $pendingLink && VisitorProfile::query()->where('user_id', $operation->account_id)->exists() => 'linking_conflict',
            $pendingLink => 'linking_pending',
            default => 'no_account',
        };
        if ($operation && ($request->user()->can(Access::LINK_ACCOUNT) && $operation->purpose === 'link'
            || $request->user()->can(Access::PROVISION_ACCOUNT) && $operation->purpose === 'provision')) {
            $data['account_operation'] = $operation->only(['id', 'purpose', 'status', 'expires_at']);
        }
        if ((!$linked || $data['account_status'] === 'activation_cancelled') && $request->user()->can(Access::PROVISION_ACCOUNT)) {
            $data['can_verify_email'] = (bool) filter_var($visitor->contact_email, FILTER_VALIDATE_EMAIL)
                && (!$linked || strcasecmp($linked->email, $visitor->contact_email) === 0);
        }
        return $this->data($data, $status);
    }

    private function visitorData(Request $request, VisitorProfile $visitor, ?object $revision, ?object $willingness, ?string $stage): array
    {
        $actor = $request->user();
        $data = [
            'id' => $visitor->id, 'name' => $visitor->displayName(),
            'classification' => $visitor->classification, 'registered_at' => $visitor->registered_at,
            'classified_by' => $visitor->classified_by, 'classified_at' => $visitor->classified_at,
            'registered_by' => $visitor->registered_by, 'archived_at' => $visitor->archived_at,
            'enrollment' => $visitor->openEnrollment ? [
                ...$visitor->openEnrollment->only(['id', 'status', 'current_stage_id']), 'current_stage_label' => $stage,
            ] : null,
        ];
        if ($actor->can(Access::CONTACT)) {
            $data['email'] = $visitor->contactEmail();
            $data['phone_number'] = $visitor->contactNumber();
        }
        if ($actor->can(Access::CREATE)) {
            $reason = $this->workflow->eligibility($visitor, $revision, $willingness);
            $data['eligibility'] = ['can_enroll' => $reason === null, 'reason' => $reason];
            $data['willingness'] = $willingness ? [
                'id' => $willingness->id, 'willing' => (bool) $willingness->willing, 'confirmed_at' => $willingness->confirmed_at,
            ] : null;
        }

        return $data;
    }

    private function data(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }

    private function page(LengthAwarePaginator $page, array $extra = []): JsonResponse
    {
        return response()->json([
            'data' => $page->items(),
            'links' => ['prev' => $page->previousPageUrl(), 'next' => $page->nextPageUrl()],
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
            ...$extra,
        ]);
    }
}
