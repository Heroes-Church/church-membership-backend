<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration 
{
    public function up(): void
    {
        // Some installations already have the extended physical model.
        if (!Schema::hasTable('community_groups')) {
            Schema::create('community_groups', function (Blueprint $t) {
                $t->id();
                $t->foreignId('church_id')->constrained();
                $t->string('name', 150);
                $t->string('description', 500)->nullable();
                $t->foreignId('leader_member_id')->nullable()->constrained('members');
                $t->boolean('is_active')->default(true);
                $t->timestamps();
            });
        }
        if (!Schema::hasTable('community_group_members')) {
            Schema::create('community_group_members', function (Blueprint $t) {
                $t->id();
                $t->foreignId('church_id')->constrained();
                $t->foreignId('community_group_id')->constrained();
                $t->foreignId('member_id')->constrained('members');
                $t->string('role', 100)->nullable();
                $t->date('joined_at')->nullable();
                $t->date('left_at')->nullable();
                $t->timestamps();
                $t->unique(['community_group_id', 'member_id']);
            });
        }
        foreach (['announcement_community_groups' => 'community_group', 'announcement_ministries' => 'ministry'] as $table => $target) {
            if (!Schema::hasTable($table)) {
                Schema::create($table, function (Blueprint $t) use ($target) {
                    $t->foreignId('announcement_id')->constrained()->cascadeOnDelete();
                    $t->foreignId($target.'_id')->constrained()->cascadeOnDelete();
                    $t->primary(['announcement_id', $target.'_id']);
                });
            }
        }
        Schema::table('announcements', function (Blueprint $t) {
            $t->dateTime('confirmed_gathering_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        // Group memberships and audiences may predate this migration.
        Schema::table('announcements', fn (Blueprint $t) => $t->dropColumn('confirmed_gathering_at'));
    }
};
