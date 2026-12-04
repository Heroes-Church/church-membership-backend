<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $conflicts = DB::table('attendance_records')
            ->whereNull('attendance_identity_id')
            ->count();

        if ($conflicts > 0) {
            throw new RuntimeException("Attendance hardening aborted: {$conflicts} historical attendance records have no attendance_identity_id. Run and review the Phase B backfill before retrying.");
        }

        $duplicates = DB::table('attendance_records')
            ->select('church_id', 'attendance_session_id', 'attendance_identity_id')
            ->whereNotNull('attendance_identity_id')
            ->groupBy('church_id', 'attendance_session_id', 'attendance_identity_id')
            ->havingRaw('COUNT(*) > 1')
            ->count();

        if ($duplicates > 0) {
            throw new RuntimeException("Attendance hardening aborted: {$duplicates} duplicate attendance groups would conflict with the identity uniqueness constraint.");
        }

        $mismatchedIdentityRecords = DB::table('attendance_records as r')
            ->join('attendance_identities as i', 'i.id', '=', 'r.attendance_identity_id')
            ->whereColumn('r.church_id', '!=', 'i.church_id')
            ->count();
        if ($mismatchedIdentityRecords > 0) {
            throw new RuntimeException("Attendance hardening aborted: {$mismatchedIdentityRecords} records have cross-church attendance identities.");
        }

        $mismatchedSessions = DB::table('attendance_records as r')
            ->join('attendance_sessions as s', 's.id', '=', 'r.attendance_session_id')
            ->whereColumn('r.church_id', '!=', 's.church_id')
            ->count();
        if ($mismatchedSessions > 0) {
            throw new RuntimeException("Attendance hardening aborted: {$mismatchedSessions} records belong to sessions from another church.");
        }

        Schema::table('attendance_records', function (Blueprint $table): void {
            $table->unique(
                ['church_id', 'attendance_session_id', 'attendance_identity_id'],
                'attendance_session_identity_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table): void {
            $table->dropUnique('attendance_session_identity_unique');
        });
    }
};
