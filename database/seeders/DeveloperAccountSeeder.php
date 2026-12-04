<?php

namespace Database\Seeders;

use App\Models\User;
use App\Support\AuditTrail;
use App\Support\CurrentChurch;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Permission\Models\Role;

class DeveloperAccountSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Developer accounts may only be provisioned in local or testing environments.');
        }

        $email = filter_var(env('HEROESCIMS_DEVELOPER_EMAIL'), FILTER_VALIDATE_EMAIL);
        $password = env('HEROESCIMS_DEVELOPER_PASSWORD');
        if (! $email || ! is_string($password) || strlen($password) < 12) {
            throw new RuntimeException('Set HEROESCIMS_DEVELOPER_EMAIL and a 12-character-or-longer HEROESCIMS_DEVELOPER_PASSWORD before provisioning.');
        }

        $churchId = app(CurrentChurch::class)->id();
        $developer = DB::transaction(function () use ($email, $password, $churchId): User {
            $developer = User::query()->where('church_id', $churchId)->where('email', strtolower($email))->lockForUpdate()->first();
            if (! $developer) {
                $developer = User::query()->create([
                    'church_id' => $churchId,
                    'name' => 'HeroesCIMS Developer',
                    'email' => strtolower($email),
                    'password' => $password,
                    'email_verified_at' => now(),
                    'is_active' => true,
                ]);
                $developer->assignRole(Role::findOrCreate('Developer', 'web'));
                AuditTrail::record('developer.account_provisioned', $developer, [], [
                    'church_id' => $churchId,
                    'role' => 'Developer',
                    'source' => 'DeveloperAccountSeeder',
                ]);
            } else {
                if (! $developer->hasRole('Developer', 'web')) {
                    $developer->assignRole(Role::findOrCreate('Developer', 'web'));
                    AuditTrail::record('developer.role_assigned', $developer, [], ['role' => 'Developer']);
                }
            }
            return $developer;
        }, 3);

        $this->command?->info('Developer account provisioning completed without changing an existing password.');
    }
}
