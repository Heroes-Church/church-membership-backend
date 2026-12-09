<?php

namespace Database\Seeders;

use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\FamilyGroup;
use App\Models\MemberProfile;
use App\Models\MemberStatus;
use App\Models\Ministry;
use App\Models\MinistryMember;
use App\Models\Service;
use App\Models\User;
use App\Services\AttendanceIdentityService;
use App\Support\AuditTrail;
use Carbon\CarbonInterface;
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
            $activeStatus = MemberStatus::query()->firstOrCreate(
                ['church_id' => $admin->church_id, 'code' => 'active'],
                ['name' => 'Active']
            );

            $members = [
                [
                    'first' => 'Juan',
                    'last' => 'Santos',
                    'email' => 'demo.juan@heroescims.test',
                    'family_id' => $santosFamily->id,
                    'phone' => '09171000001',
                    'city' => 'Quezon City',
                    'ministries' => ['Engage', 'Serves'],
                    'lighthouse' => 'BGC Lighthouse',
                ],
                [
                    'first' => 'Maria',
                    'last' => 'Santos',
                    'email' => 'demo.maria@heroescims.test',
                    'family_id' => $santosFamily->id,
                    'phone' => '09171000002',
                    'city' => 'Quezon City',
                    'ministries' => ['Little Heroes'],
                    'lighthouse' => 'BGC Lighthouse',
                ],
                [
                    'first' => 'Pedro',
                    'last' => 'Santos',
                    'email' => 'demo.pedro@heroescims.test',
                    'family_id' => $santosFamily->id,
                    'phone' => '09171000003',
                    'city' => 'Quezon City',
                    'ministries' => ['Tech', 'Youth Ministry'],
                    'lighthouse' => 'Ortigas Lighthouse (Thursday)',
                ],
                [
                    'first' => 'Ana',
                    'last' => 'Reyes',
                    'email' => 'demo.ana@heroescims.test',
                    'family_id' => $reyesFamily->id,
                    'phone' => '09171000004',
                    'city' => 'Makati City',
                    'ministries' => ['Gathers'],
                    'lighthouse' => 'Ortigas Lighthouse (Sunday)',
                ],
                [
                    'first' => 'Jose',
                    'last' => 'Reyes',
                    'email' => 'demo.jose@heroescims.test',
                    'family_id' => $reyesFamily->id,
                    'phone' => '09171000005',
                    'city' => 'Makati City',
                    'ministries' => ['HOST'],
                    'lighthouse' => 'Family Lighthouse',
                ],
                [
                    'first' => 'Elena',
                    'last' => 'Reyes',
                    'email' => 'demo.elena@heroescims.test',
                    'family_id' => $reyesFamily->id,
                    'phone' => '09171000006',
                    'city' => 'Makati City',
                    'ministries' => ['Create', 'Heroes Social'],
                    'lighthouse' => 'Family Lighthouse',
                ],
            ];

            $profiles = [];
            $profilesByEmail = [];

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
                            'phone_number' => $data['phone'],
                            'city_municipality' => $data['city'],
                            'email' => $data['email'],
                        ]
                    );

                if ($profile->wasRecentlyCreated) {
                    $profile->family_group_id = $data['family_id'];
                    $profile->member_status_id = $activeStatus->id;
                    $profile->date_joined = now()->subMonths(6);
                    $profile->save();
                    AuditTrail::record('family.attached', $profile, ['family_group_id' => null], [
                        'family_group_id' => $data['family_id'],
                    ], 'demo_seeder');
                } else {
                    $dirty = false;
                    if (! $profile->phone_number) {
                        $profile->phone_number = $data['phone'];
                        $dirty = true;
                    }
                    if (! $profile->city_municipality) {
                        $profile->city_municipality = $data['city'];
                        $dirty = true;
                    }
                    if ($profile->membershipStatus?->code === 'unclassified') {
                        $profile->member_status_id = $activeStatus->id;
                        $profile->date_joined ??= now()->subMonths(6);
                        $dirty = true;
                    }
                    if ($dirty) {
                        $profile->save();
                    }
                }

                $profiles[] = $profile;
                $profilesByEmail[$data['email']] = $profile;
            }

            // Seed ministries participation for demo members.
            foreach ($members as $data) {
                $profile = $profilesByEmail[$data['email']];
                foreach ($data['ministries'] as $ministryName) {
                    $ministry = Ministry::query()->firstOrCreate(
                        ['church_id' => $admin->church_id, 'name' => $ministryName],
                        ['description' => $ministryName . ' ministry team.', 'is_active' => true]
                    );
                    $hasActive = MinistryMember::query()
                        ->where('ministry_id', $ministry->id)
                        ->where('member_id', $profile->id)
                        ->whereNull('left_at')
                        ->exists();
                    if (! $hasActive) {
                        MinistryMember::query()->create([
                            'ministry_id' => $ministry->id,
                            'member_id' => $profile->id,
                            'role' => 'Member',
                            'joined_at' => now()->subMonths(3)->toDateString(),
                        ]);
                    }
                }
            }

            // Seed Lighthouses (community groups) matching onboarding options and assign demo members.
            $lighthouseDefs = [
                'BGC Lighthouse' => [
                    'description' => 'Meets every Wednesday at 7:00 PM · Led by Elder Wash.',
                    'leader_email' => 'demo.juan@heroescims.test',
                ],
                'Ortigas Lighthouse (Thursday)' => [
                    'description' => 'Meets every Thursday at 6:00 PM · Led by Pastor Noel.',
                    'leader_email' => 'demo.pedro@heroescims.test',
                ],
                'Ortigas Lighthouse (Sunday)' => [
                    'description' => '1st and 3rd Sundays, lunch after service · Led by Elder Jojo.',
                    'leader_email' => 'demo.ana@heroescims.test',
                ],
                'Family Lighthouse' => [
                    'description' => '2nd and 4th Sundays, lunch after service · Led by Deacon Nathan.',
                    'leader_email' => 'demo.jose@heroescims.test',
                ],
            ];
            $lighthouseIds = [];
            foreach ($lighthouseDefs as $lhName => $meta) {
                $existingGroup = DB::table('community_groups')
                    ->where('church_id', $admin->church_id)
                    ->where('name', $lhName)
                    ->first();
                if ($existingGroup) {
                    $lighthouseIds[$lhName] = $existingGroup->id;
                } else {
                    $lighthouseIds[$lhName] = DB::table('community_groups')->insertGetId([
                        'church_id' => $admin->church_id,
                        'name' => $lhName,
                        'description' => $meta['description'],
                        'leader_member_id' => $profilesByEmail[$meta['leader_email']]->id ?? null,
                        'is_active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            foreach ($members as $data) {
                $profile = $profilesByEmail[$data['email']];
                $groupId = $lighthouseIds[$data['lighthouse']];
                $inGroup = DB::table('community_group_members')
                    ->where('church_id', $admin->church_id)
                    ->where('community_group_id', $groupId)
                    ->where('member_id', $profile->id)
                    ->whereNull('left_at')
                    ->exists();
                if (! $inGroup) {
                    DB::table('community_group_members')->insert([
                        'church_id' => $admin->church_id,
                        'community_group_id' => $groupId,
                        'member_id' => $profile->id,
                        'role' => $data['email'] === $lighthouseDefs[$data['lighthouse']]['leader_email'] ? 'Leader' : 'Member',
                        'joined_at' => now()->subMonths(4),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            // Seed a church-wide announcement and upcoming Lighthouse gathering notices.
            if (! DB::table('announcements')->where('church_id', $admin->church_id)->where('title', 'Sunday Worship Celebration')->exists()) {
                DB::table('announcements')->insert([
                    'church_id' => $admin->church_id,
                    'created_by' => $admin->id,
                    'title' => 'Sunday Worship Celebration',
                    'body' => 'Join us this Sunday at 9:00 AM for worship and fellowship. Bring your Digital Church ID for quick check-in.',
                    'is_active' => true,
                    'published_at' => now()->subDay(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            foreach ($lighthouseIds as $lhName => $groupId) {
                $title = $lhName . ' Gathering';
                if (! DB::table('announcements')->where('church_id', $admin->church_id)->where('title', $title)->exists()) {
                    $announcementId = DB::table('announcements')->insertGetId([
                        'church_id' => $admin->church_id,
                        'created_by' => $admin->id,
                        'title' => $title,
                        'body' => 'Midweek Lighthouse fellowship, prayer, and sharing.',
                        'is_active' => true,
                        'published_at' => now()->subHours(6),
                        'confirmed_gathering_at' => now()->addDays(3)->setTime(19, 0),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    DB::table('announcement_community_groups')->insert([
                        'announcement_id' => $announcementId,
                        'community_group_id' => $groupId,
                    ]);
                }
            }

            $service = Service::query()->firstOrCreate(
                ['name' => 'General service']
            );

            $lastSunday = now('Asia/Manila')->previous(CarbonInterface::SUNDAY)->setTime(9, 0)->utc();

            // Open Sunday session for the attendance demonstration.
            $openSession = AttendanceSession::query()
                ->firstOrCreate(
                    ['title' => 'Demo Sunday Worship'],
                    [
                        'service_id' => $service->id,
                        'status' => 'open',
                        'started_at' => $lastSunday,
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
                        'checked_in_at' => $lastSunday->copy()->addMinutes(5),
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
