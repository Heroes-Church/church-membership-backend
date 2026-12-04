<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\VisitorProfile;
use App\Support\CurrentChurch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BackfillVisitorProfiles extends Command
{
    protected $signature = 'visitors:backfill {--apply : Create undetermined visitor records after reviewing the preview}';

    protected $description = 'Preview or backfill visitors from verified public registration audit events in the current church';

    public function handle(CurrentChurch $church): int
    {
        $expected = DB::table('audit_logs')->where('audit_logs.church_id', $church->id())
            ->join('users', function ($join): void {
                $join->on('users.church_id', '=', 'audit_logs.church_id')->on('users.id', '=', 'audit_logs.subject_id');
            })
            ->whereNotNull('users.email_verified_at')->where('audit_logs.subject_type', 'users')
            ->where('audit_logs.action', 'account.created')
            ->whereIn('audit_logs.changes->context', ['guest_registration', 'member_registration'])
            ->selectRaw('users.id, MIN(audit_logs.occurred_at) as registered_at')->groupBy('users.id');

        $candidates = DB::query()->fromSub($expected, 'verified_registrations');
        $hasTable = Schema::hasTable('visitor_profiles');
        if ($hasTable) {
            $candidates->whereNotExists(fn ($query) => $query->from('visitor_profiles')
                ->where('church_id', $church->id())->whereColumn('user_id', 'verified_registrations.id'));
        }
        $this->info('Visitor records to create as undetermined: '.$candidates->count());
        $ambiguous = User::query()->role('Guest')->whereNotIn('users.id', (clone $expected)->select('users.id'));
        if ($hasTable) {
            $ambiguous->whereNotIn('users.id', VisitorProfile::query()->select('user_id'));
        }
        $this->line(' Guest-role accounts without verified registration evidence for staff review: '.$ambiguous->count());

        if (!$this->option('apply')) {
            return self::SUCCESS;
        }
        if (!$hasTable) {
            $this->error('Apply the visitor schema before running the backfill.');
            return self::FAILURE;
        }
        $created = 0;
        $candidates->chunkById(200, function ($rows) use (&$created): void {
            $users = User::query()->whereIn('id', $rows->pluck('id'))->get()->keyBy('id');
            foreach ($rows as $row) {
                $user = $users->get($row->id);
                if ($user) {
                    $created += (int) VisitorProfile::recordRegistration($user, $row->registered_at)->wasRecentlyCreated;
                }
            }
        });
        $this->info("Created $created visitor records.");

        return self::SUCCESS;
    }
}
