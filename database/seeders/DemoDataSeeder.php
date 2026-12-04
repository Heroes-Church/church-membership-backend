<?php

namespace Database\Seeders;

use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\FamilyGroup;
use App\Models\MemberProfile;
use App\Models\Service;
use App\Models\User;
use App\Services\AttendanceIdentityService;
use App\Support\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        // Never populate a live database with demo accounts.
        if (! app()->environment('local')) {
            throw new \RuntimeException(
                'Demo data can only be seeded locally.'
            );
        }

        DB::transaction(function (): void {
            $admin = User::query()
                ->where('email', 'admin@heroescims.test')
                ->firstOrFail();

            if (! $admin->hasRole('Admin')) {
                throw new \RuntimeException(
                    'Seed the local Admin account first.'
                );
            }

            // Two sample families.
            $santosFamily = FamilyGroup::query()
                ->firstOrCreate([
                    'name' => 'Demo Santos Family',
                ]);

            $reyesFamily = FamilyGroup::query()
                ->firstOrCreate([
                    'name' => 'Demo Reyes Family',
                ]);

            // Fictional member accounts.
            $members = [
                [
                    'first' => 'Juan',
                    'last' => 'Santos',
                    'email' => 'demo.juan@heroescims.test',
                    'family_id' => $santosFamily->id,
                ],
                [
                    'first' => 'Maria',
                    'last' => 'Santos',
                    'email' => 'demo.maria@heroescims.test',
                    'family_id' => $santosFamily->id,
                ],
                [
                    'first' => 'Pedro',
                    'last' => 'Santos',
                    'email' => 'demo.pedro@heroescims.test',
                    'family_id' => $santosFamily->id,
                ],
                [
                    'first' => 'Ana',
                    'last' => 'Reyes',
                    'email' => 'demo.ana@heroescims.test',
                    'family_id' => $reyesFamily->id,
                ],
                [
                    'first' => 'Jose',
                    'last' => 'Reyes',
                    'email' => 'demo.jose@heroescims.test',
                    'family_id' => $reyesFamily->id,
                ],
                [
                    'first' => 'Elena',
                    'last' => 'Reyes',
                    'email' => 'demo.elena@heroescims.test',
                    'family_id' => $reyesFamily->id,
                ],
            ];

            $profiles = [];

            foreach ($members as $data) {
                // Never take over an existing non-demo account.
                $user = User::query()->firstOrCreate(
                    ['email' => $data['email']],
                    [
                        'name' => $data['first'] . ' ' . $data['last'],
                        'password' => 'DemoPass123!',
                    ]
                );

                if ($user->wasRecentlyCreated) {
                    $user->forceFill([
                        'email_verified_at' => now(),
                        'is_active' => true,
                    ])->save();

                    $user->assignRole('Member');
                } elseif (! $user->hasRole('Member')) {
                    throw new \RuntimeException(
                        'Demo email belongs to a non-member account.'
                    );
                }

                $profile = MemberProfile::query()
                    ->firstOrCreate(
                        ['user_id' => $user->id],
                        [
                            'first_name' => $data['first'],
                            'last_name' => $data['last'],
                            'date_of_birth' => '2000-01-01',
                            'gender' => 'Prefer not to say',
                        ]
                    );

                if ($profile->wasRecentlyCreated) {
                    $profile->family_group_id = $data['family_id'];
                    $profile->save();
                    AuditTrail::record('family.attached', $profile, ['family_group_id' => null], [
                        'family_group_id' => $data['family_id'],
                    ], 'demo_seeder');
                }

                $profiles[] = $profile;
            }

            $service = Service::query()->firstOrCreate(
                ['name' => 'General service']
            );

            // Open session for the attendance demonstration.
            $openSession = AttendanceSession::query()
                ->firstOrCreate(
                    ['title' => 'Demo Sunday Worship'],
                    [
                        'service_id' => $service->id,
                        'status' => 'open',
                        'started_at' => now(),
                        'started_by' => $admin->id,
                    ]
                );

            if ($openSession->wasRecentlyCreated) {
                AuditTrail::record('attendance.opened', $openSession, [], ['status' => 'open'], 'demo_seeder');
            }

            // Serialize demo writes with ordinary attendance recording.
            $openSession = AttendanceSession::query()->lockForUpdate()->findOrFail($openSession->id);
            foreach (array_slice($profiles, 0, 4) as $profile) {
                $existing = AttendanceRecord::query()->where('attendance_session_id', $openSession->id);
                if ((clone $existing)->where('member_id', $profile->id)->exists() || $openSession->status !== 'open') {
                    continue;
                }
                $identity = app(AttendanceIdentityService::class)->forMember($profile, 'demo_seeder');
                if ((clone $existing)->where('attendance_identity_id', $identity->id)->exists()) {
                    continue;
                }
                $record = AttendanceRecord::query()->firstOrCreate(
                    [
                        'attendance_session_id' => $openSession->id,
                        'member_id' => $profile->id,
                    ],
                    [
                        'checked_in_by' => $admin->id,
                        'attendance_identity_id' => $identity->id,
                        'check_in_method' => 'manual',
                        'checked_in_at' => now(),
                    ]
                );
                if ($record->wasRecentlyCreated) {
                    AuditTrail::record('attendance.checked_in', $record, [], [
                        'attendance_session_id' => $openSession->id,
                        'member_id' => $profile->id,
                        'attendance_identity_id' => $identity->id,
                    ], 'demo_seeder');
                }
            }

            // A second empty session for live check-in demos.
            $eveningSession = AttendanceSession::query()->firstOrCreate(
                ['title' => 'Demo Evening Worship'],
                [
                    'service_id' => $service->id,
                    'status' => 'open',
                    'started_at' => now(),
                    'started_by' => $admin->id,
                ]
            );
            if ($eveningSession->wasRecentlyCreated) {
                AuditTrail::record('attendance.opened', $eveningSession, [], ['status' => 'open'], 'demo_seeder');
            }
        });

        $this->command?->info(
            'HeroesCIMS demo data seeded successfully.'
        );
    }
}
