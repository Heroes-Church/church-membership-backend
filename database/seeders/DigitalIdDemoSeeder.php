<?php

namespace Database\Seeders;

use App\Models\MemberProfile;
use App\Models\User;
use App\Services\AttendanceCredentialService;
use App\Services\AttendanceIdentityService;
use Illuminate\Database\Seeder;
use RuntimeException;

class DigitalIdDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('DigitalIdDemoSeeder may only run in local or testing environments.');
        }

        $issuer = User::query()
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['Admin', 'Superadmin', 'Developer']))
            ->orderBy('id')
            ->first()
            ?? User::query()->orderBy('id')->first();

        if (! $issuer) {
            return;
        }

        $identities = app(AttendanceIdentityService::class);
        $credentials = app(AttendanceCredentialService::class);

        $issued = 0;
        $skipped = 0;

        foreach (MemberProfile::query()->whereNull('archived_at')->orderBy('id')->get() as $member) {
            $identity = $identities->forMember($member, 'demo_seeder');
            if ($identity->activeCredential()->exists()) {
                $skipped++;
                continue;
            }
            $credentials->issue($identity, $issuer->id);
            $issued++;
        }

        $this->command?->info("Digital IDs processed: {$issued} issued, {$skipped} already active.");
    }
}
