<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('community_group_join_requests')) {
            Schema::create('community_group_join_requests', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('church_id')->constrained('churches')->cascadeOnDelete();
                $table->foreignId('community_group_id')->constrained('community_groups')->cascadeOnDelete();
                $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
                $table->string('status', 20)->default('pending');
                $table->text('notes')->nullable();
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('review_notes')->nullable();
                $table->timestamps();

                $table->index(['church_id', 'community_group_id', 'status'], 'cg_join_req_group_status_idx');
                $table->index(['church_id', 'member_id', 'status'], 'cg_join_req_member_status_idx');
            });
        }

        if (! Schema::hasTable('lighthouse_gathering_rsvps')) {
            Schema::create('lighthouse_gathering_rsvps', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('church_id')->constrained('churches')->cascadeOnDelete();
                $table->foreignId('announcement_id')->constrained('announcements')->cascadeOnDelete();
                $table->foreignId('community_group_id')->constrained('community_groups')->cascadeOnDelete();
                $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
                $table->string('status', 20);
                $table->timestamp('responded_at');
                $table->timestamps();

                $table->unique(['announcement_id', 'member_id'], 'lg_rsvp_announcement_member_uq');
                $table->index(['church_id', 'community_group_id', 'announcement_id'], 'lg_rsvp_group_ann_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('lighthouse_gathering_rsvps');
        Schema::dropIfExists('community_group_join_requests');
    }
};
