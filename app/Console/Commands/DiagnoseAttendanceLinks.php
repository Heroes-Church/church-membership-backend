<?php

namespace App\Console\Commands;

use App\Support\CurrentChurch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DiagnoseAttendanceLinks extends Command
{
    protected $signature = 'attendance:diagnose-links';

    protected $description = 'Report missing attendance identity links for the configured church';

    public function handle(CurrentChurch $church): int
    {
        $churchId = $church->id();
        $records = DB::table('attendance_records')->where('church_id', $churchId);
        $this->info('Database '.DB::connection()->getDatabaseName().', church '.$churchId);

        (clone $records)->whereNull('attendance_identity_id')->orderBy('id')
            ->chunkById(200, function ($rows) use ($records, $churchId): void {
                foreach ($rows as $row) {
                    $member = DB::table('members')->where('church_id', $churchId)->where('id', $row->member_id)->first();
                    $sessionExists = DB::table('attendance_sessions')->where('church_id', $churchId)
                        ->where('id', $row->attendance_session_id)->exists();
                    if (!$member || !$sessionExists) {
                        $this->line("Record {$row->id}: missing or out-of-church member or session.");
                        continue;
                    }

                    $visitors = $member->user_id === null ? collect() : DB::table('visitor_profiles')
                        ->where('church_id', $churchId)->where('user_id', $member->user_id)->pluck('id');
                    $identities = DB::table('attendance_identities')->where('church_id', $churchId)
                        ->where(fn ($query) => $query->where('member_id', $member->id)->orWhereIn('visitor_profile_id', $visitors))
                        ->get();
                    $identity = $identities->first();
                    if ($visitors->count() > 1 || $identities->count() > 1
                        || ($identity?->member_id !== null && (int) $identity->member_id !== (int) $member->id)
                        || ($identity?->visitor_profile_id !== null && !$visitors->contains($identity->visitor_profile_id))) {
                        $this->line("Record {$row->id}: ambiguous identity mapping.");
                        continue;
                    }

                    $duplicate = (clone $records)->where('attendance_session_id', $row->attendance_session_id)->where('id', '!=', $row->id)
                        ->where(function ($query) use ($row, $identity): void {
                            $query->where('member_id', $row->member_id);
                            if ($identity) {
                                $query->orWhere('attendance_identity_id', $identity->id);
                            }
                        })->exists();
                    $result = match (true) {
                        $duplicate => 'duplicate attendance in this session',
                        $identity !== null => 'candidate identity '.$identity->id.' requires review',
                        default => 'no identity found; review before creating one',
                    };
                    $this->line("Record {$row->id}: {$result}.");
                }
            });

        $this->info('Read-only diagnostic completed.');

        return self::SUCCESS;
    }
}
