<?php

namespace App\Services;

use App\Models\MemberProfile;
use App\Models\MemberStatus;
use App\Models\MembershipProcessEnrollment as Enrollment;
use App\Models\User;
use App\Models\VisitorProfile;
use App\Support\AuditTrail;
use App\Support\CurrentChurch;
use App\Support\MembershipEnrollmentAccess as Access;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class MembershipEnrollmentService
{
    public function records(string $table): Builder
    {
        return DB::table($table)->where('church_id', app(CurrentChurch::class)->id());
    }

    public function activeRevision(): ?object
    {
        if (!config('membership-enrollment.enabled')) {
            return null;
        }

        return $this->records('membership_workflow_revisions')->where('active', true)
            ->whereNotNull('approved_at')->where('approved_at', '<=', now())->whereNotNull('approved_by')->first();
    }

    public function eligibility(VisitorProfile $visitor, ?object $revision, ?object $willingness): ?string
    {
        if ($visitor->archived_at !== null) {
            return 'visitor_archived';
        }
        if (!$visitor->user || !$visitor->user->email_verified_at || !$visitor->user->is_active || $visitor->user->activation_pending_at) {
            return 'account_ineligible';
        }
        $profile = $visitor->user->memberProfile;
        if ($profile && ($profile->archived_at || $profile->membershipStatus?->code !== 'unclassified')) {
            return 'profile_ineligible';
        }
        if ($visitor->openEnrollment) {
            return 'open_enrollment_exists';
        }
        if (!$revision) {
            return 'approved_workflow_unavailable';
        }
        if (!$willingness || !$willingness->willing) {
            return 'willingness_not_confirmed';
        }

        return null;
    }

    public function classify(int $visitorId, array $data): VisitorProfile
    {
        return DB::transaction(function () use ($visitorId, $data) {
            $visitor = VisitorProfile::query()->lockForUpdate()->findOrFail($visitorId);
            abort_if($visitor->archived_at !== null, 409, 'Restore the visitor before changing classification.');
            $previous = $visitor->classification;
            if ($previous !== $data['classification']) {
                $visitor->update(['classification' => $data['classification'], 'classified_by' => auth()->id(), 'classified_at' => now()]);
                $this->record($visitor, 'classification_changed', ['classification' => $previous],
                    ['classification' => $visitor->classification], $data['reason'] ?? null);
            }

            return $visitor;
        });
    }

    public function recordWillingness(int $visitorId, array $data): object
    {
        return DB::transaction(function () use ($visitorId, $data) {
            $visitor = VisitorProfile::query()->lockForUpdate()->findOrFail($visitorId);
            abort_if($visitor->archived_at !== null, 409, 'Restore the visitor before recording willingness.');
            $confirmed = CarbonImmutable::parse($data['confirmed_at'])->utc();
            $previous = $visitor->willingness_event_id
                ? $this->records('visitor_willingness_events')->find($visitor->willingness_event_id) : null;
            abort_if($previous && $confirmed->lt(CarbonImmutable::parse($previous->confirmed_at, 'UTC')), 409,
                'A newer willingness confirmation already exists.');
            $id = DB::table('visitor_willingness_events')->insertGetId([
                'church_id' => $visitor->church_id, 'visitor_profile_id' => $visitor->id,
                'recorded_by' => auth()->id(), 'willing' => $data['willing'], 'confirmed_at' => $confirmed,
                'reason' => $data['reason'] ?? null, 'created_at' => now(),
            ]);
            $visitor->update(['willingness_event_id' => $id]);
            $this->record($visitor, 'willingness_recorded', ['event_id' => $previous?->id], [
                'event_id' => $id, 'willing' => (bool) $data['willing'],
            ], $data['reason'] ?? null);

            return $this->records('visitor_willingness_events')->find($id);
        });
    }

    public function enroll(int $visitorId, array $data): Enrollment
    {
        try {
            return DB::transaction(function () use ($visitorId, $data) {
                $visitor = VisitorProfile::query()->lockForUpdate()->findOrFail($visitorId);
                $revision = $this->activeRevision();
                abort_unless($revision, 409, 'No approved membership workflow is active.');
                $willingness = $this->records('visitor_willingness_events')->where('visitor_profile_id', $visitorId)
                    ->find($data['willingness_event_id']);
                abort_unless($willingness && $visitor->willingness_event_id == $willingness->id, 409,
                    'Select the current willingness confirmation.');
                $blocked = $this->eligibility($visitor, $revision, $willingness);
                abort_if($blocked !== null, 409, "Visitor cannot be enrolled: $blocked.");
                $stage = $this->stages((int) $revision->id)->first();
                abort_unless($stage, 409, 'The approved workflow has no starting stage.');
                $this->validateAssignee($data['assigned_to'] ?? null);
                $enrollment = Enrollment::query()->create([
                    'visitor_profile_id' => $visitorId, 'revision_id' => $revision->id, 'current_stage_id' => $stage->id,
                    'status' => 'in_progress', 'enrolled_at' => now(), 'enrolled_by' => auth()->id(),
                    'assigned_to' => $data['assigned_to'] ?? null, 'willingness_event_id' => $willingness->id,
                ]);
                $this->record($visitor, 'enrolled', [], [
                    'status' => 'in_progress', 'stage_id' => $stage->id, 'assigned_to' => $enrollment->assigned_to,
                ], enrollment: $enrollment);

                return $enrollment;
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'The visitor already has an open membership enrollment.');
        }
    }

    public function stages(int $revision): Builder
    {
        return $this->records('membership_process_stages')->where('revision_id', $revision)->orderBy('position');
    }

    public function assign(int $id, array $data): Enrollment
    {
        return DB::transaction(function () use ($id, $data) {
            $enrollment = Enrollment::query()->lockForUpdate()->findOrFail($id);
            abort_if($enrollment->closed_at !== null, 409, 'Closed enrollments cannot be reassigned.');
            $this->validateAssignee($data['assigned_to']);
            $before = $enrollment->only('assigned_to');
            $enrollment->assigned_to = $data['assigned_to'];
            if ($enrollment->isDirty('assigned_to')) {
                $enrollment->save();
                $this->record($enrollment->visitor, 'assignment_changed', $before,
                    $enrollment->only('assigned_to'), $data['reason'], $enrollment);
            }

            return $enrollment;
        });
    }

    private function validateAssignee(?int $id): void
    {
        if ($id === null) {
            return;
        }
        $staff = User::query()->where('is_active', true)->whereNotNull('email_verified_at')
            ->whereNull('activation_pending_at')->find($id);
        if (!$staff || !$staff->can(Access::VIEW) || !$staff->can(Access::PROGRESS) || $staff->memberProfile?->archived_at) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'assigned_to' => 'Select active, verified staff authorized to manage progress in this church.',
            ]);
        }
    }

    public function requirements(Enrollment $enrollment): array
    {
        $latest = $this->records('membership_stage_progress')->where('enrollment_id', $enrollment->id)
            ->selectRaw('MAX(id) as id')->groupBy('requirement_id');
        $results = $this->records('membership_stage_progress')->whereIn('id', $latest)
            ->get(['requirement_id', 'result', 'verified_by', 'verified_at'])->keyBy('requirement_id');

        return $this->records('membership_stage_requirements')->where('stage_id', $enrollment->current_stage_id)
            ->orderBy('id')->get()->map(function ($requirement) use ($results) {
                $requirement->verification = $results->get($requirement->id);
                return $requirement;
            })->all();
    }

    public function availableActions(Enrollment $enrollment, User $actor, array $requirements): array
    {
        if ($enrollment->closed_at !== null) {
            return [];
        }

        $actions = [];

        if ($actor->can(Access::VIEW)) {
            $revision = $this->records('membership_workflow_revisions')->find($enrollment->revision_id);
            $stages = $this->stages($enrollment->revision_id)->get();
            $stage = $stages->firstWhere('id', $enrollment->current_stage_id);
            $nextStages = $this->nextStages($enrollment, $revision, $stage->position)->pluck('id');
            $next = $nextStages->first();
            $inProgress = $enrollment->status === 'in_progress';
            $requirementsMet = $this->requirementsMet($requirements);

            if ($inProgress && $actor->can(Access::VERIFY) && $requirements) {
                $actions['verify'] = true;
            }
            if ($actor->can(Access::PROGRESS)) {
                if ($inProgress && $requirementsMet && $next) {
                    $actions['advance'] = ['next_stage_id' => $next, 'next_stage_ids' => $nextStages->all()];
                }
                if ($revision->allows_pause && $inProgress) {
                    $actions['pause'] = true;
                }
                if ($revision->allows_pause && $enrollment->status === 'paused') {
                    $actions['resume'] = true;
                }
                if ($revision->allows_withdrawal) {
                    $actions['withdraw'] = true;
                }
            }
            if ($inProgress && $requirementsMet && $stage->allows_referral && $actor->can(Access::REFER)) {
                $actions['refer'] = true;
            }
            if ($actor->can(Access::ASSIGN)) {
                $actions['assign'] = true;
            }
        }

        if (
            $enrollment->status === 'referred_for_review'
            && $actor->can(Access::REVIEW)
            && $actor->can(Access::DECIDE)
            && ($enrollment->visitor?->user_id === null || (int) $enrollment->visitor->user_id !== (int) $actor->id)
        ) {
            $actions['decide'] = true;
        }

        return $actions;
    }

    private function requirementsMet(array $requirements): bool
    {
        return collect($requirements)->every(fn ($item) =>
            !$item->required || in_array($item->verification?->result, $item->allows_exception ? ['verified', 'exception'] : ['verified'], true)
        );
    }

    public function verify(int $id, array $data): object
    {
        return DB::transaction(function () use ($id, $data) {
            $enrollment = Enrollment::query()->lockForUpdate()->findOrFail($id);
            abort_unless($enrollment->status === 'in_progress', 409, 'The enrollment must be in progress.');
            $requirement = $this->records('membership_stage_requirements')->where('stage_id', $enrollment->current_stage_id)
                ->find($data['requirement_id']);
            abort_unless($requirement, 409, 'The requirement is not in the current stage.');
            abort_if($data['result'] === 'exception' && !$requirement->allows_exception, 422,
                'This requirement does not allow an exception.');
            $result = DB::table('membership_stage_progress')->insertGetId([
                'church_id' => $enrollment->church_id, 'enrollment_id' => $id, 'requirement_id' => $requirement->id,
                'verified_by' => auth()->id(), 'verified_at' => now(), 'result' => $data['result'], 'note' => $data['note'] ?? null,
            ]);
            $this->record($enrollment->visitor, 'requirement_verified', [], [
                'requirement_id' => $requirement->id, 'result' => $data['result'], 'verification_id' => $result,
            ], $data['note'] ?? null, $enrollment);

            return $this->records('membership_stage_progress')->find($result);
        });
    }

    public function transition(int $id, array $data): Enrollment
    {
        return DB::transaction(function () use ($id, $data) {
            $enrollment = Enrollment::query()->lockForUpdate()->findOrFail($id);
            abort_unless((int) $enrollment->current_stage_id === (int) $data['expected_stage_id'], 409, 'The current stage has changed.');
            $action = $data['action'];
            $status = $enrollment->status;
            $revision = $this->records('membership_workflow_revisions')->find($enrollment->revision_id);
            $change = match ($action) {
                'advance' => $status === 'in_progress' ? $this->nextStage($enrollment, $data['next_stage_id']) : null,
                'pause' => $revision->allows_pause && $status === 'in_progress' ? ['status' => 'paused'] : null,
                'resume' => $revision->allows_pause && $status === 'paused' ? ['status' => 'in_progress'] : null,
                'withdraw' => $revision->allows_withdrawal && $enrollment->closed_at === null
                    ? ['status' => 'withdrawn', 'closed_at' => now()] : null,
                'refer' => $status === 'in_progress' ? $this->referral($enrollment) : null,
            };
            abort_unless($change, 409, 'That transition is unavailable in the current state.');
            $before = $enrollment->only(['status', 'current_stage_id']);
            $enrollment->update($change);
            $this->record($enrollment->visitor, $action, $before,
                $enrollment->only(['status', 'current_stage_id']), $data['reason'] ?? null, $enrollment);

            return $enrollment;
        });
    }

    private function nextStage(Enrollment $enrollment, int $next): array
    {
        $current = $this->stages($enrollment->revision_id)->find($enrollment->current_stage_id);
        $revision = $this->records('membership_workflow_revisions')->find($enrollment->revision_id);
        abort_unless($this->nextStages($enrollment, $revision, $current->position)->pluck('id')->contains($next),
            409, 'Select an approved next stage.');
        abort_unless($this->requirementsMet($this->requirements($enrollment)), 409, 'Verify all required items before progressing.');

        return ['current_stage_id' => $next];
    }

    private function nextStages(Enrollment $enrollment, object $revision, int $position): Builder
    {
        $stages = $this->stages($enrollment->revision_id);
        if (!(int) ($revision->version ?? 0)) {
            return $stages->where('position', '>', $position)->limit(1);
        }

        return $stages->whereIn('id', $this->records('membership_workflow_transitions')
            ->where('revision_id', $revision->id)->where('from_stage_id', $enrollment->current_stage_id)->select('to_stage_id'));
    }

    private function referral(Enrollment $enrollment): array
    {
        $stage = $this->stages($enrollment->revision_id)->find($enrollment->current_stage_id);
        abort_unless($stage->allows_referral && $this->requirementsMet($this->requirements($enrollment)), 409,
            'Referral is unavailable until the approved stage requirements are met.');

        return ['status' => 'referred_for_review', 'referred_at' => now()];
    }

    public function decide(int $id, array $data): array
    {
        return DB::transaction(function () use ($id, $data): array {
            $enrollment = Enrollment::query()->lockForUpdate()->findOrFail($id);
            $visitor = VisitorProfile::query()->lockForUpdate()->findOrFail($enrollment->visitor_profile_id);
            $account = $visitor->user_id
                ? User::query()->lockForUpdate()->find($visitor->user_id)
                : null;

            abort_if(
                $enrollment->closed_at !== null || $enrollment->status !== 'referred_for_review',
                409,
                'This enrollment is not awaiting a membership decision.'
            );
            abort_if(
                (int) $enrollment->current_stage_id !== (int) $data['expected_stage_id'],
                409,
                'The current stage has changed.'
            );
            abort_if(
                $visitor->user_id !== null && (int) $visitor->user_id === (int) auth()->id(),
                403,
                'You cannot decide your own membership application.'
            );

            $decidedAt = now();

            if ($data['decision'] === 'approved') {
                abort_if($visitor->archived_at !== null, 409, 'Archived visitors cannot be approved for membership.');
                abort_unless(
                    $account
                    && (int) $account->church_id === (int) $enrollment->church_id
                    && $account->is_active === true
                    && $account->email_verified_at !== null
                    && $account->activation_pending_at === null,
                    409,
                    'The applicant account is not eligible for membership approval.'
                );

                $profile = MemberProfile::query()->where('user_id', $account->id)->lockForUpdate()->first();
                if ($profile) {
                    abort_if(
                        $profile->archived_at !== null || $profile->membershipStatus?->code !== 'unclassified',
                        409,
                        'The applicant member profile is not eligible for membership approval.'
                    );
                } else {
                    $firstName = trim((string) ($data['first_name'] ?? ''));
                    $lastName = trim((string) ($data['last_name'] ?? ''));
                    $missing = [];
                    if ($firstName === '') {
                        $missing['first_name'] = ['First name is required when creating a member profile.'];
                    }
                    if ($lastName === '') {
                        $missing['last_name'] = ['Last name is required when creating a member profile.'];
                    }
                    if ($missing !== []) {
                        throw ValidationException::withMessages($missing);
                    }

                    $profile = MemberProfile::query()->create([
                        'user_id' => $account->id,
                        'first_name' => $firstName,
                        'last_name' => $lastName,
                        'email' => $visitor->contactEmail() ?? $account->email,
                        'phone_number' => $visitor->contactNumber(),
                    ]);
                }

                $activeStatus = MemberStatus::query()->firstOrCreate(
                    ['church_id' => $enrollment->church_id, 'code' => 'active'],
                    ['name' => 'Active']
                );

                $beforeProfile = [
                    'member_status_id' => $profile->member_status_id,
                    'date_joined' => $profile->date_joined instanceof \DateTimeInterface
                        ? $profile->date_joined->toISOString()
                        : $profile->date_joined,
                ];
                $profile->member_status_id = $activeStatus->id;
                $profile->date_joined = $profile->date_joined ?? $decidedAt;
                $profile->save();
                $afterProfile = [
                    'member_status_id' => $profile->member_status_id,
                    'date_joined' => $profile->date_joined instanceof \DateTimeInterface
                        ? $profile->date_joined->toISOString()
                        : $profile->date_joined,
                ];
                AuditTrail::record('member.approved', $profile, $beforeProfile, $afterProfile);

                if ($account->hasRole('Guest', 'web') || !$account->hasAnyRole(['Member', 'Leader'], 'web')) {
                    $beforeRoles = $account->getRoleNames()->all();
                    if ($account->hasRole('Guest', 'web')) {
                        $account->removeRole('Guest');
                    }
                    $account->assignRole(Role::findOrCreate('Member', 'web'));
                    $account->unsetRelation('roles');
                    AuditTrail::record('user.role_changed', $account, ['roles' => $beforeRoles], ['roles' => $account->getRoleNames()->all()]);
                }

                app(AttendanceIdentityService::class)->forMember($profile, 'membership_approval');
            }

            DB::table('membership_final_decisions')->insert([
                'church_id' => $enrollment->church_id,
                'enrollment_id' => $enrollment->id,
                'decision' => $data['decision'],
                'decided_by' => auth()->id(),
                'decided_at' => $decidedAt,
            ]);

            $enrollment->update(['closed_at' => $decidedAt]);

            $this->record(
                $visitor,
                $data['decision'],
                ['closed_at' => null],
                ['closed_at' => $enrollment->closed_at?->toISOString(), 'decision' => $data['decision']],
                $data['reason'] ?? null,
                $enrollment
            );

            return [
                ...$enrollment->toArray(),
                'final_decision' => [
                    'decision' => $data['decision'],
                    'decided_by' => auth()->id(),
                    'decided_at' => $decidedAt->toISOString(),
                ],
            ];
        });
    }

    private function record(VisitorProfile $visitor, string $event, array $before, array $after, ?string $note = null, ?Enrollment $enrollment = null): void
    {
        DB::table('membership_process_history')->insert([
            'church_id' => $visitor->church_id, 'visitor_profile_id' => $visitor->id, 'enrollment_id' => $enrollment?->id,
            'actor_id' => auth()->id(), 'event' => $event, 'occurred_at' => now(), 'note' => $note,
            'changes' => json_encode(['before' => $before, 'after' => $after], JSON_THROW_ON_ERROR),
        ]);
        AuditTrail::record('membership_workflow.'.$event, $enrollment ?? $visitor, $before, $after);
    }
}
