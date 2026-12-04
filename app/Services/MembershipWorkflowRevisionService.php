<?php

namespace App\Services;

use App\Models\Church;
use App\Models\MembershipWorkflowRevision as Revision;
use App\Support\AuditTrail;
use App\Support\CurrentChurch;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MembershipWorkflowRevisionService
{
    public function __construct(private readonly MembershipEnrollmentService $workflow) {}

    public function detail(Revision $revision): array
    {
        $stages = $this->workflow->stages($revision->id)->get();
        $requirements = $this->workflow->records('membership_stage_requirements')
            ->whereIn('stage_id', $stages->pluck('id'))->orderBy('id')->get()->groupBy('stage_id');
        $codes = $stages->pluck('code', 'id');
        $edges = $this->workflow->records('membership_workflow_transitions')
            ->where('revision_id', $revision->id)->orderBy('id')->get();
        if ($revision->version === 0) {
            // Legacy approved revisions continue to use sequential progression.
            $edges = $stages->zip($stages->slice(1)->values())->filter(fn ($pair) => $pair[1])
                ->map(fn ($pair) => (object) ['from_stage_id' => $pair[0]->id, 'to_stage_id' => $pair[1]->id]);
        }

        return [
            ...$revision->toArray(),
            'rules' => ['allows_pause' => (bool) $revision->allows_pause, 'allows_withdrawal' => (bool) $revision->allows_withdrawal],
            'stages' => $stages->map(fn ($stage) => [
                'id' => $stage->id, 'code' => $stage->code, 'label' => $stage->label,
                'position' => (int) $stage->position, 'allows_referral' => (bool) $stage->allows_referral,
                'requirements' => $requirements->get($stage->id, collect())->map(fn ($item) => [
                    'id' => $item->id, 'code' => $item->code, 'label' => $item->label,
                    'required' => (bool) $item->required, 'allows_exception' => (bool) $item->allows_exception,
                ])->values()->all(),
            ])->all(),
            'transitions' => $edges->map(fn ($edge) => ['from' => $codes[$edge->from_stage_id], 'to' => $codes[$edge->to_stage_id]])
                ->values()->all(),
        ];
    }

    public function save(array $data, ?int $id = null): Revision
    {
        $this->validateStructure($data, false);

        return DB::transaction(function () use ($data, $id): Revision {
            $revision = $id === null ? new Revision : Revision::query()->lockForUpdate()->findOrFail($id);
            abort_if($revision->approved_at !== null || $revision->active, 409, 'Published workflow revisions are immutable.');
            abort_if($id !== null && $this->workflow->records('membership_process_enrollments')->where('revision_id', $id)->exists(),
                409, 'A workflow with existing enrollments cannot be edited.');
            abort_if($id !== null && $revision->version !== (int) $data['version'], 409, 'The draft has changed. Reload and try again.');
            $before = $id === null ? [] : $this->detail($revision);
            $revision->fill(['label' => $data['label'], 'version' => $revision->version + 1, ...$data['rules']])->save();
            $this->replaceDraftDefinition($revision, $data);
            $this->record($revision, $id === null ? 'draft_created' : 'draft_updated', $before, $this->detail($revision));

            return $revision;
        });
    }

    public function validateRevision(Revision $revision): void
    {
        $this->validateStructure($this->detail($revision), true);
    }

    public function activate(int $id, array $data): Revision
    {
        abort_unless(config('membership-enrollment.enabled'), 409, 'Membership workflow activation is disabled pending church approval.');

        return DB::transaction(function () use ($id, $data): Revision {
            Church::query()->lockForUpdate()->findOrFail(app(CurrentChurch::class)->id());
            $revision = Revision::query()->lockForUpdate()->findOrFail($id);
            abort_if($revision->approved_at !== null || $revision->active, 409, 'Only an unpublished draft can be activated.');
            abort_unless($revision->version > 0 && $revision->version === (int) $data['version'], 409, 'The draft has changed. Reload and try again.');
            $this->validateRevision($revision);
            $previous = Revision::query()->where('active', true)->lockForUpdate()->first();
            if ($previous) {
                $previous->update(['active' => false]);
                $this->record($previous, 'retired', ['active' => true], ['active' => false]);
            }
            $revision->update([
                'active' => true, 'approved_at' => now(), 'approved_by' => auth()->id(),
                'approval_reference' => $data['approval_reference'],
            ]);
            $this->record($revision, 'activated', ['active' => false], [
                'active' => true, 'approval_reference' => $data['approval_reference'],
            ]);

            return $revision;
        });
    }

    private function validateStructure(array $data, bool $complete): void
    {
        $stages = collect($data['stages'])->keyBy('code');
        foreach ($stages as $stage) {
            $codes = array_column($stage['requirements'], 'code');
            if (count($codes) !== count(array_unique($codes))) {
                throw ValidationException::withMessages(['stages' => "Requirement codes must be unique in stage {$stage['code']}."]);
            }
        }
        $edges = [];
        foreach ($data['transitions'] as $i => $edge) {
            $from = $stages->get($edge['from']);
            $to = $stages->get($edge['to']);
            if (!$from || !$to || $from['position'] >= $to['position'] || isset($edges[$edge['from']][$edge['to']])) {
                throw ValidationException::withMessages(["transitions.$i" => 'Use a unique forward transition between stages in this revision.']);
            }
            $edges[$edge['from']][$edge['to']] = true;
        }
        if (!$complete) {
            return;
        }

        $first = $stages->sortBy('position')->first();
        if (!$first) {
            throw ValidationException::withMessages(['stages' => 'Define at least one stage before activation.']);
        }
        $reachable = [$first['code'] => true];
        foreach ($stages->sortBy('position') as $code => $stage) {
            if (!isset($reachable[$code])) {
                throw ValidationException::withMessages(['transitions' => "Stage $code is unreachable from the first stage."]);
            }
            if (empty($edges[$code]) && !$stage['allows_referral']) {
                throw ValidationException::withMessages(['stages' => "Terminal stage $code must allow referral."]);
            }
            $reachable += $edges[$code] ?? [];
        }
    }

    private function replaceDraftDefinition(Revision $revision, array $data): void
    {
        $stages = $this->workflow->stages($revision->id);
        $oldIds = (clone $stages)->pluck('id');
        $this->workflow->records('membership_workflow_transitions')->where('revision_id', $revision->id)->delete();
        $this->workflow->records('membership_stage_requirements')->whereIn('stage_id', $oldIds)->delete();
        $this->workflow->records('membership_process_stages')->whereIn('id', $oldIds)->delete();
        $ids = [];
        foreach ($data['stages'] as $stage) {
            $stageId = DB::table('membership_process_stages')->insertGetId([
                'church_id' => $revision->church_id, 'revision_id' => $revision->id, 'code' => $stage['code'],
                'label' => $stage['label'], 'position' => $stage['position'], 'allows_referral' => $stage['allows_referral'],
            ]);
            $ids[$stage['code']] = $stageId;
            foreach ($stage['requirements'] as $item) {
                DB::table('membership_stage_requirements')->insert([
                    'church_id' => $revision->church_id, 'stage_id' => $stageId, ...$item,
                ]);
            }
        }
        foreach ($data['transitions'] as $edge) {
            DB::table('membership_workflow_transitions')->insert([
                'church_id' => $revision->church_id, 'revision_id' => $revision->id,
                'from_stage_id' => $ids[$edge['from']], 'to_stage_id' => $ids[$edge['to']],
            ]);
        }
    }

    private function record(Revision $revision, string $event, array $before, array $after): void
    {
        DB::table('membership_workflow_revision_history')->insert([
            'church_id' => $revision->church_id, 'revision_id' => $revision->id, 'actor_id' => auth()->id(),
            'event' => $event, 'occurred_at' => now(),
            'details' => json_encode(['before' => $before, 'after' => $after], JSON_THROW_ON_ERROR),
        ]);
        AuditTrail::record('membership_workflow.'.$event, $revision, [], ['version' => $revision->version, 'active' => $revision->active]);
    }
}
