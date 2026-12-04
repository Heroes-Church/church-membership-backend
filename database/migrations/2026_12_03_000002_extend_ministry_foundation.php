<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LEGACY_UNIQUE = 'member_ministries_member_id_ministry_id_unique';
    private const ACTIVE_UNIQUE = 'member_ministries_active_assignment_unique';
    private const HISTORY_INDEX = 'member_ministries_history_index';
    private const INTEREST_INDEX = 'member_interests_status_index';

    public function up(): void
    {
        Schema::table('member_ministries', function (Blueprint $table): void {
            $table->unsignedBigInteger('active_member_id')->nullable()
                ->virtualAs('CASE WHEN left_at IS NULL THEN member_id ELSE NULL END');
            // Keep these indexes separate from the existing composite foreign-key indexes.
            $table->unique(['active_member_id', 'ministry_id', 'church_id'], self::ACTIVE_UNIQUE);
            $table->index(['member_id', 'church_id', 'left_at', 'ministry_id'], self::HISTORY_INDEX);
        });
        Schema::table('member_ministries', fn (Blueprint $table) => $table->dropUnique(self::LEGACY_UNIQUE));

        Schema::table('member_interests', function (Blueprint $table): void {
            $table->enum('status', ['pending', 'accepted', 'declined', 'withdrawn'])->default('pending');
            $table->index(['status', 'church_id', 'ministry_id'], self::INTEREST_INDEX);
        });
    }

    public function down(): void
    {
        $hasRejoins = DB::table('member_ministries')->select('member_id', 'ministry_id')
            ->groupBy('member_id', 'ministry_id')->havingRaw('COUNT(*) > 1')->exists();

        if ($hasRejoins || DB::table('member_interests')->where('status', '<>', 'pending')->exists()) {
            throw new RuntimeException('Rollback would lose ministry history or interest status. Preserve the current schema.');
        }

        Schema::table('member_ministries', fn (Blueprint $table) =>
            $table->unique(['member_id', 'ministry_id'], self::LEGACY_UNIQUE));
        Schema::table('member_ministries', function (Blueprint $table): void {
            $table->dropUnique(self::ACTIVE_UNIQUE);
            $table->dropIndex(self::HISTORY_INDEX);
        });
        Schema::table('member_ministries', fn (Blueprint $table) => $table->dropColumn('active_member_id'));

        Schema::table('member_interests', fn (Blueprint $table) => $table->dropIndex(self::INTEREST_INDEX));
        Schema::table('member_interests', fn (Blueprint $table) => $table->dropColumn('status'));
    }
};
