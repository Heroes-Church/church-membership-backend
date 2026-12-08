<?php

namespace Database\Seeders;

use App\Models\User;
use App\Support\CurrentChurch;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $this->call(RolePermissionSeeder::class);

        $churchId = app(CurrentChurch::class)->id();
        User::firstOrCreate([
            'church_id' => $churchId,
            'email' => 'test@example.com',
        ], [
            'name' => 'Test User',
            'email_verified_at' => now(),
            'password' => 'password',
        ]);

        if (! app()->environment('local')) {
            return;
        }

        DB::transaction(function () use ($churchId): void {
            $developer = User::firstOrCreate([
                'church_id' => $churchId,
                'email' => 'admin@heroescims.test',
            ], [
                'name' => 'HeroesCIMS Local Developer',
                'email_verified_at' => now(),
                'password' => 'localheroescims',
            ]);

            // Only grant access to an account created by this seeder or already holding Admin/Developer.
            if ($developer->wasRecentlyCreated) {
                $developer->syncRoles(['Developer', 'Admin']);
            } elseif ($developer->hasAnyRole(['Admin', 'Developer'])) {
                if ($developer->name === 'HeroesCIMS Local Admin') {
                    $developer->forceFill(['name' => 'HeroesCIMS Local Developer'])->save();
                }
                $developer->syncRoles(['Developer', 'Admin']);
            } else {
                throw new \RuntimeException('The local developer email is already used by a non-admin account.');
            }

            $churchAdmin = User::firstOrCreate([
                'church_id' => $churchId,
                'email' => 'churchadmin@heroescims.test',
            ], [
                'name' => 'HeroesCIMS Church Admin',
                'email_verified_at' => now(),
                'password' => 'localheroescims',
            ]);

            if ($churchAdmin->wasRecentlyCreated) {
                $churchAdmin->assignRole('Admin');
            } elseif (! $churchAdmin->hasRole('Admin')) {
                throw new \RuntimeException('The local church admin email is already used by a non-admin account.');
            }
        });
    }
}
