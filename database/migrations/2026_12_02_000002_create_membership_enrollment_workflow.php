<?php

use App\Support\MembershipEnrollmentAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visitor_profiles', function (Blueprint $table): void {
            $this->identity($table);
            $this->user($table, 'user_id');
            $this->user($table, 'classified_by', true);
            $table->dateTime('registered_at')->nullable();
            $table->dateTime('classified_at')->nullable();
            $table->enum('classification', ['undetermined', 'visiting_guest', 'newcomer'])->default('undetermined');
            $table->unsignedBigInteger('willingness_event_id')->nullable();
            $table->unique(['church_id', 'user_id']);
            $table->index(['church_id', 'classification', 'id']);
        });

        Schema::create('membership_workflow_revisions', function (Blueprint $table): void {
            $this->identity($table);
            $table->string('label', 100);
            $this->user($table, 'approved_by', true);
            $table->dateTime('approved_at')->nullable();
            $table->boolean('active')->default(false);
            $table->boolean('allows_pause')->default(false);
            $table->boolean('allows_withdrawal')->default(false);
            $table->unsignedBigInteger('active_church_id')->nullable()
                ->virtualAs('CASE WHEN active = 1 THEN church_id ELSE NULL END');
            $table->unique('active_church_id');
        });

        Schema::create('membership_process_stages', function (Blueprint $table): void {
            $this->identity($table);
            $this->parent($table, 'revision_id', 'membership_workflow_revisions', 'workflow_stage_revision_fk');
            $table->string('code', 64);
            $table->string('label', 120);
            $table->unsignedSmallInteger('position');
            $table->boolean('allows_referral')->default(false);
            $table->unique(['church_id', 'revision_id', 'id'], 'workflow_stage_revision_key');
            $table->unique(['church_id', 'revision_id', 'position'], 'workflow_stage_position_unique');
            $table->unique(['church_id', 'revision_id', 'code'], 'workflow_stage_code_unique');
        });

        Schema::create('membership_stage_requirements', function (Blueprint $table): void {
            $this->identity($table);
            $this->parent($table, 'stage_id', 'membership_process_stages', 'workflow_requirement_stage_fk');
            $table->string('code', 64);
            $table->string('label', 120);
            $table->boolean('required')->default(true);
            $table->boolean('allows_exception')->default(false);
            $table->unique(['church_id', 'stage_id', 'code'], 'workflow_requirement_code_unique');
        });

        Schema::create('visitor_willingness_events', function (Blueprint $table): void {
            $this->identity($table);
            $this->parent($table, 'visitor_profile_id', 'visitor_profiles', 'willingness_visitor_fk');
            $this->user($table, 'recorded_by');
            $table->boolean('willing');
            $table->dateTime('confirmed_at');
            $table->string('reason', 500)->nullable();
            $table->unique(['church_id', 'visitor_profile_id', 'id'], 'willingness_visitor_key');
        });

        Schema::table('visitor_profiles', function (Blueprint $table): void {
            $table->foreign(['church_id', 'id', 'willingness_event_id'], 'visitor_current_willingness_fk')
                ->references(['church_id', 'visitor_profile_id', 'id'])->on('visitor_willingness_events');
        });

        Schema::create('membership_process_enrollments', function (Blueprint $table): void {
            $this->identity($table);
            $this->parent($table, 'visitor_profile_id', 'visitor_profiles', 'enrollment_visitor_fk');
            $this->parent($table, 'revision_id', 'membership_workflow_revisions', 'enrollment_revision_fk');
            $this->user($table, 'enrolled_by');
            $this->user($table, 'assigned_to', true);
            $table->unsignedBigInteger('current_stage_id');
            $table->unsignedBigInteger('willingness_event_id');
            $table->enum('status', ['in_progress', 'paused', 'withdrawn', 'referred_for_review']);
            $table->dateTime('enrolled_at');
            $table->dateTime('closed_at')->nullable();
            $table->dateTime('referred_at')->nullable();
            $table->unsignedBigInteger('open_visitor_id')->nullable()
                ->virtualAs('CASE WHEN closed_at IS NULL THEN visitor_profile_id ELSE NULL END');
            $table->unique(['church_id', 'open_visitor_id'], 'membership_one_open_enrollment');
            $table->unique(['church_id', 'visitor_profile_id', 'id'], 'enrollment_visitor_key');
            $table->index(['church_id', 'revision_id', 'current_stage_id', 'closed_at'], 'enrollment_board_idx');
            $table->foreign(['church_id', 'revision_id', 'current_stage_id'], 'enrollment_current_stage_fk')
                ->references(['church_id', 'revision_id', 'id'])->on('membership_process_stages');
            $table->foreign(['church_id', 'visitor_profile_id', 'willingness_event_id'], 'enrollment_willingness_fk')
                ->references(['church_id', 'visitor_profile_id', 'id'])->on('visitor_willingness_events');
        });

        Schema::create('membership_stage_progress', function (Blueprint $table): void {
            $this->identity($table);
            $this->parent($table, 'enrollment_id', 'membership_process_enrollments', 'stage_progress_enrollment_fk');
            $this->parent($table, 'requirement_id', 'membership_stage_requirements', 'stage_progress_requirement_fk');
            $this->user($table, 'verified_by');
            $table->enum('result', ['verified', 'not_met', 'exception']);
            $table->dateTime('verified_at');
            $table->string('note', 500)->nullable();
            $table->index(['church_id', 'enrollment_id', 'requirement_id', 'id'], 'stage_progress_latest_idx');
        });

        Schema::create('membership_process_history', function (Blueprint $table): void {
            $this->identity($table);
            $this->parent($table, 'visitor_profile_id', 'visitor_profiles', 'workflow_history_visitor_fk');
            $this->user($table, 'actor_id');
            $table->unsignedBigInteger('enrollment_id')->nullable();
            $table->string('event', 40);
            $table->json('changes');
            $table->dateTime('occurred_at');
            $table->string('note', 500)->nullable();
            $table->foreign(['church_id', 'visitor_profile_id', 'enrollment_id'], 'workflow_history_enrollment_fk')
                ->references(['church_id', 'visitor_profile_id', 'id'])->on('membership_process_enrollments');
            $table->index(['church_id', 'enrollment_id', 'id'], 'workflow_history_enrollment_idx');
        });

        foreach (array_keys(MembershipEnrollmentAccess::LABELS) as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function identity(Blueprint $table): void
    {
        $table->id();
        $table->foreignId('church_id')->constrained('churches');
        $table->unique(['church_id', 'id']);
        $table->dateTime('created_at')->nullable();
        $table->dateTime('updated_at')->nullable();
    }

    private function parent(Blueprint $table, string $column, string $parent, string $name): void
    {
        $table->unsignedBigInteger($column);
        $table->foreign(['church_id', $column], $name)->references(['church_id', 'id'])->on($parent);
    }

    private function user(Blueprint $table, string $column, bool $nullable = false): void
    {
        $table->unsignedBigInteger($column)->nullable($nullable);
        $table->foreign(['church_id', $column])->references(['church_id', 'id'])->on('users');
    }

    public function down(): void
    {
        Schema::dropIfExists('membership_process_history');
        Schema::dropIfExists('membership_stage_progress');
        Schema::dropIfExists('membership_process_enrollments');
        Schema::table('visitor_profiles', fn (Blueprint $table) => $table->dropForeign('visitor_current_willingness_fk'));
        Schema::dropIfExists('visitor_willingness_events');
        Schema::dropIfExists('membership_stage_requirements');
        Schema::dropIfExists('membership_process_stages');
        Schema::dropIfExists('membership_workflow_revisions');
        Schema::dropIfExists('visitor_profiles');
    }
};
