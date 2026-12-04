<?php

use App\Support\MembershipEnrollmentAccess as Access;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visitor_profiles', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable()->change();
        });
        Schema::table('visitor_profiles', function (Blueprint $table): void {
            $table->string('name', 160)->nullable();
            $table->string('contact_email', 255)->nullable();
            $table->string('contact_number', 30)->nullable();
            $table->boolean('contact_email_overridden')->default(false);
            $table->boolean('contact_number_overridden')->default(false);
            $table->unsignedBigInteger('registered_by')->nullable();
            $table->dateTime('archived_at')->nullable();
            $table->unsignedBigInteger('archived_by')->nullable();
            $table->string('archive_reason', 500)->nullable();
            $table->char('creation_key_hash', 64)->nullable();
            $table->char('creation_payload_hash', 64)->nullable();
            foreach (['registered_by', 'archived_by'] as $column) {
                $table->foreign(['church_id', $column])->references(['church_id', 'id'])->on('users');
            }
            $table->unique(['church_id', 'creation_key_hash'], 'visitor_registration_retry_unique');
            $table->index(['church_id', 'archived_at', 'id'], 'visitor_archive_listing_idx');
        });

        Schema::table('membership_workflow_revisions', function (Blueprint $table): void {
            $table->unsignedInteger('version')->default(0);
            $table->string('approval_reference', 255)->nullable();
        });

        Schema::create('membership_workflow_transitions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('church_id');
            $table->unsignedBigInteger('revision_id');
            $table->unsignedBigInteger('from_stage_id');
            $table->unsignedBigInteger('to_stage_id');
            $table->unique(['church_id', 'revision_id', 'from_stage_id', 'to_stage_id'], 'workflow_transition_unique');
            foreach (['from_stage_id', 'to_stage_id'] as $column) {
                $table->foreign(['church_id', 'revision_id', $column], 'workflow_transition_'.$column.'_fk')
                    ->references(['church_id', 'revision_id', 'id'])->on('membership_process_stages');
            }
        });

        Schema::create('membership_workflow_revision_history', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('church_id');
            $table->unsignedBigInteger('revision_id');
            $table->unsignedBigInteger('actor_id');
            $table->string('event', 40);
            $table->json('details');
            $table->dateTime('occurred_at');
            $table->foreign(['church_id', 'revision_id'], 'workflow_revision_history_revision_fk')
                ->references(['church_id', 'id'])->on('membership_workflow_revisions');
            $table->foreign(['church_id', 'actor_id'], 'workflow_revision_history_actor_fk')
                ->references(['church_id', 'id'])->on('users');
            $table->index(['church_id', 'revision_id', 'id'], 'workflow_revision_history_idx');
        });

        foreach (array_keys(Access::MANAGEMENT_LABELS) as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        throw new RuntimeException('Visitor management migration requires a reviewed recovery plan to reverse.');
    }
};
