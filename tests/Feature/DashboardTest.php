<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_requires_an_activated_authenticated_account(): void
    {
        $this->getJson('/api/v1/dashboard')->assertUnauthorized();
        $user = User::factory()->create();
        $user->forceFill(['activation_pending_at'=>now()])->save();
        $this->actingAs($user,'sanctum')->getJson('/api/v1/dashboard')->assertUnauthorized();
    }

    public function test_member_only_sees_three_recent_eligible_published_notices(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('Member');
        $church = $user->church_id;
        $group = DB::table('community_groups')->insertGetId(['church_id'=>$church,'name'=>'Other group']);
        foreach (range(1,7) as $i) {
            $id = DB::table('announcements')->insertGetId(['church_id'=>$church,'created_by'=>$user->id,
                'title'=>'Notice '.$i, 'body'=>'Notice body', 'is_active'=>$i!==6,
                'published_at'=>$i===7 ? now()->addDay() : now()->subDays(8-$i)]);
            if ($i===5) DB::table('announcement_community_groups')->insert(['announcement_id'=>$id,'community_group_id'=>$group]);
        }
        $this->actingAs($user,'sanctum')->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('admin',false)->assertJsonCount(3,'announcements')
            ->assertJsonPath('missing', ['First name', 'Last name', 'Contact number', 'City or municipality'])
            ->assertJsonPath('announcements.0.title','Notice 4')->assertJsonPath('announcements.2.title','Notice 2')
            ->assertJsonPath('gathering',null)->assertJsonMissingPath('tasks');
        $this->getJson('/api/v1/dashboard/attendance-history')->assertOk()->assertJsonCount(0,'data');
    }

    public function test_admin_sunday_total_matches_staff_checkins_and_member_history_is_personal(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create()->assignRole('Admin');
        $person = User::factory()->create()->assignRole('Member');
        $other = User::factory()->create()->assignRole('Member');
        $session = \App\Models\AttendanceSession::create([
            'title'=>'Sunday morning','started_at'=>'2026-11-29 01:00:00','status'=>'open','started_by'=>$admin->id,
        ]);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-01 00:00:00', 'UTC'));
        foreach ([$person,$other] as $user) {
            $profile = $user->memberProfile()->create(['first_name'=>'Test','last_name'=>'Member']);
            $identity = app(\App\Services\AttendanceIdentityService::class)->forMember($profile);
            \App\Models\AttendanceRecord::create([
                'attendance_session_id'=>$session->id,'member_id'=>$profile->id,'attendance_identity_id'=>$identity->id,
                'checked_in_by'=>$admin->id,'checked_in_at'=>'2026-11-29 01:05:00','check_in_method'=>'manual',
            ]);
        }
        $this->actingAs($admin,'sanctum')->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('admin',true)->assertJsonPath('sunday.0.check_ins',2);
        $this->actingAs($person,'sanctum')->getJson('/api/v1/dashboard/attendance-history')
            ->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.service','Sunday morning');
    }

    public function test_admin_dashboard_includes_permission_scoped_newcomers_and_upcoming_birthdays(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create()->assignRole('Admin');
        \Spatie\Permission\Models\Permission::findOrCreate('visitors.view', 'web');
        $admin->givePermissionTo('visitors.view');
        $this->travelTo(\Carbon\Carbon::parse('2026-12-08 12:00:00', 'UTC'));

        \App\Models\AttendanceSession::create([
            'title' => 'Community night',
            'session_type' => 'event',
            'venue' => 'Church hall',
            'status' => 'open',
            'started_at' => '2026-12-10 18:00:00',
            'started_by' => $admin->id,
        ]);
        \App\Models\AttendanceSession::create([
            'title' => 'Closed event',
            'session_type' => 'event',
            'venue' => 'Church hall',
            'status' => 'closed',
            'started_at' => '2026-12-11 18:00:00',
            'started_by' => $admin->id,
        ]);
        \App\Models\MemberProfile::create([
            'first_name' => 'Soon',
            'last_name' => 'Birthday',
            'date_of_birth' => '1990-12-09',
        ]);
        \App\Models\MemberProfile::create([
            'first_name' => 'Later',
            'last_name' => 'Birthday',
            'date_of_birth' => '1990-12-14',
        ]);
        \App\Models\MemberProfile::create([
            'first_name' => 'Outside',
            'last_name' => 'Birthday',
            'date_of_birth' => '1990-12-15',
        ]);
        \App\Models\VisitorProfile::create([
            'name' => 'Newcomer',
            'classification' => 'newcomer',
            'registered_at' => '2026-12-07 10:00:00',
        ]);
        \App\Models\VisitorProfile::create([
            'name' => 'Returning guest',
            'classification' => 'visiting_guest',
            'registered_at' => '2026-12-08 10:00:00',
        ]);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('upcoming_events.0.title', 'Community night')
            ->assertJsonPath('upcoming_events.0.venue', 'Church hall')
            ->assertJsonCount(1, 'upcoming_events')
            ->assertJsonPath('birthdays.0.name', 'Soon Birthday')
            ->assertJsonPath('birthdays.0.next_birthday', '2026-12-09')
            ->assertJsonCount(2, 'birthdays')
            ->assertJsonMissingPath('birthdays.0.date_of_birth')
            ->assertJsonPath('newcomers.0.name', 'Newcomer')
            ->assertJsonCount(1, 'newcomers');

        $restrictedAdmin = User::factory()->create()->assignRole('Admin');
        \Spatie\Permission\Models\Role::findByName('Admin', 'web')
            ->revokePermissionTo('visitors.view');
        $this->actingAs($restrictedAdmin, 'sanctum')->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonMissingPath('newcomers');
    }

    public function test_admin_dashboard_reports_published_announcements_and_pending_serving_requests(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create()->assignRole('Admin');
        \Spatie\Permission\Models\Permission::findOrCreate('ministries.interests.view', 'web');
        $admin->givePermissionTo('ministries.interests.view');
        $this->travelTo(\Carbon\Carbon::parse('2026-12-08 12:00:00', 'UTC'));

        foreach ([
            ['Published notice', true, now()->subDay()],
            ['Inactive notice', false, now()->subDay()],
            ['Future notice', true, now()->addDay()],
        ] as [$title, $active, $publishedAt]) {
            DB::table('announcements')->insert([
                'church_id' => $admin->church_id,
                'created_by' => $admin->id,
                'title' => $title,
                'body' => 'Announcement body',
                'is_active' => $active,
                'published_at' => $publishedAt,
            ]);
        }

        \App\Models\MinistryInterest::factory()->create(['status' => 'pending']);
        \App\Models\MinistryInterest::factory()->create(['status' => 'accepted']);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('total_announcements', 1)
            ->assertJsonPath('total_serving_requests', 1);

        $member = User::factory()->create()->assignRole('Member');
        $this->actingAs($member, 'sanctum')->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonMissingPath('total_serving_requests');
    }

    public function test_admin_attendance_trend_compares_equal_periods_and_filters_by_method(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create()->assignRole('Admin');
        $people = collect(range(1, 2))->map(fn () => User::factory()->create());
        $this->travelTo(\Carbon\Carbon::parse('2026-12-08 12:00:00', 'UTC'));

        $current = \App\Models\AttendanceSession::create([
            'title'=>'Current service','started_at'=>'2026-12-03 10:00:00','status'=>'open','started_by'=>$admin->id,
        ]);
        $previous = \App\Models\AttendanceSession::create([
            'title'=>'Previous service','started_at'=>'2026-11-27 10:00:00','status'=>'open','started_by'=>$admin->id,
        ]);

        foreach ($people as $index => $person) {
            $profile = \App\Models\MemberProfile::create([
                'user_id'=>$person->id,'first_name'=>'Test','last_name'=>'Member '.$index,
            ]);
            $identity = app(\App\Services\AttendanceIdentityService::class)->forMember($profile);
            \App\Models\AttendanceRecord::create([
                'attendance_session_id'=>$current->id,'member_id'=>$profile->id,'attendance_identity_id'=>$identity->id,
                'checked_in_by'=>$admin->id,'checked_in_at'=>'2026-12-03 10:05:00','check_in_method'=>'manual',
            ]);
            if ($index === 0) {
                \App\Models\AttendanceRecord::create([
                    'attendance_session_id'=>$previous->id,'member_id'=>$profile->id,'attendance_identity_id'=>$identity->id,
                    'checked_in_by'=>$admin->id,'checked_in_at'=>'2026-11-27 10:05:00','check_in_method'=>'qr',
                ]);
            }
        }

        $this->actingAs($admin,'sanctum')
            ->getJson('/api/v1/dashboard/attendance?from=2026-12-01&to=2026-12-07&method=all')
            ->assertOk()->assertJsonPath('total',2)->assertJsonPath('previous_total',1)
            ->assertJsonPath('change_percent',100)->assertJsonPath('trend','up');

        $this->getJson('/api/v1/dashboard/attendance?from=2026-12-01&to=2026-12-07&method=qr')
            ->assertOk()->assertJsonPath('total',0)->assertJsonPath('previous_total',1)
            ->assertJsonPath('change_percent',-100)->assertJsonPath('trend','down');
    }

    public function test_admin_attendance_trend_accepts_up_to_five_years_and_rejects_longer_ranges(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create()->assignRole('Admin');
        $this->travelTo(\Carbon\Carbon::parse('2026-12-08 12:00:00', 'UTC'));

        $this->actingAs($admin,'sanctum')
            ->getJson('/api/v1/dashboard/attendance?from=2021-12-08&to=2026-12-08')
            ->assertOk()->assertJsonPath('from','2021-12-08')
            ->assertJsonCount(60,'labels')->assertJsonCount(60,'current')
            ->assertJsonCount(60,'previous');

        $this->getJson('/api/v1/dashboard/attendance?from=2021-12-08&to=2026-12-09')
            ->assertUnprocessable()->assertJsonValidationErrors(['to']);
    }

    public function test_admin_attendance_trend_separates_sunday_services_from_events(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create()->assignRole('Admin');
        $this->travelTo(\Carbon\Carbon::parse('2026-12-08 12:00:00', 'UTC'));

        $sundaySession = \App\Models\AttendanceSession::create([
            'title' => 'Sunday Worship',
            'session_type' => 'sunday_service',
            'started_at' => '2026-12-06 10:00:00',
            'status' => 'open',
            'started_by' => $admin->id,
        ]);
        $tagalogSession = \App\Models\AttendanceSession::create([
            'title' => 'Tagalog Sunday Service',
            'session_type' => 'sunday_service',
            'congregation' => 'tagalog',
            'started_at' => '2026-12-06 10:00:00',
            'status' => 'open',
            'started_by' => $admin->id,
        ]);
        $englishSession = \App\Models\AttendanceSession::create([
            'title' => 'English Sunday Service',
            'session_type' => 'sunday_service',
            'congregation' => 'english',
            'started_at' => '2026-12-06 10:00:00',
            'status' => 'open',
            'started_by' => $admin->id,
        ]);
        $eventSession = \App\Models\AttendanceSession::create([
            'title' => 'Community Event',
            'session_type' => 'event',
            'started_at' => '2026-12-05 10:00:00',
            'status' => 'open',
            'started_by' => $admin->id,
        ]);

        foreach ([
            [$sundaySession, 1],
            [$tagalogSession, 2],
            [$englishSession, 3],
            [$eventSession, 4],
        ] as [$session, $count]) {
            foreach (range(1, $count) as $index) {
                $person = User::factory()->create();
                $profile = \App\Models\MemberProfile::create([
                    'user_id' => $person->id,
                    'first_name' => 'Attendee',
                    'last_name' => $session->session_type.$index,
                ]);
                $identity = app(\App\Services\AttendanceIdentityService::class)->forMember($profile);
                \App\Models\AttendanceRecord::create([
                    'attendance_session_id' => $session->id,
                    'member_id' => $profile->id,
                    'attendance_identity_id' => $identity->id,
                    'checked_in_by' => $admin->id,
                    'checked_in_at' => $session->started_at,
                    'check_in_method' => 'manual',
                ]);
            }
        }

        $this->actingAs($admin, 'sanctum');
        $this->getJson('/api/v1/dashboard/attendance?from=2026-12-01&to=2026-12-07&session_type=sunday_service')
            ->assertOk()
            ->assertJsonPath('total', 6)
            ->assertJsonPath('session_type', 'sunday_service')
            ->assertJsonPath('series.tagalog_sunday_service.5', 2)
            ->assertJsonPath('series.english_sunday_service.5', 3)
            ->assertJsonPath('unclassified_total', 1);
        $this->getJson('/api/v1/dashboard/attendance?from=2026-12-01&to=2026-12-07&session_type=event')
            ->assertOk()
            ->assertJsonPath('total', 4)
            ->assertJsonPath('session_type', 'event')
            ->assertJsonPath('series.events.4', 4);
        $this->getJson('/api/v1/dashboard/attendance?from=2026-12-01&to=2026-12-07&session_type=all')
            ->assertOk()
            ->assertJsonPath('total', 10)
            ->assertJsonPath('session_type', 'all')
            ->assertJsonPath('series.events.4', 4)
            ->assertJsonPath('series.tagalog_sunday_service.5', 2)
            ->assertJsonPath('series.english_sunday_service.5', 3)
            ->assertJsonPath('unclassified_total', 1);
    }

    public function test_admin_attendance_trend_includes_public_guest_checkins(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create()->assignRole('Admin');
        $this->travelTo(\Carbon\Carbon::parse('2026-12-08 12:00:00', 'UTC'));
        $session = \App\Models\AttendanceSession::create([
            'title' => 'English Sunday Service',
            'session_type' => 'sunday_service',
            'congregation' => 'english',
            'started_at' => '2026-12-06 10:00:00',
            'status' => 'open',
            'started_by' => $admin->id,
        ]);
        \App\Models\AttendanceRecord::create([
            'attendance_session_id' => $session->id,
            'member_id' => null,
            'attendance_identity_id' => null,
            'checked_in_by' => null,
            'check_in_method' => 'public',
            'checked_in_at' => '2026-12-06 10:05:00',
            'guest_first_name' => 'Maria',
            'guest_last_name' => 'Santos',
            'attendance_mode' => 'online',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/dashboard/attendance?from=2026-12-01&to=2026-12-07&session_type=sunday_service')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('series.english_sunday_service.5', 1);
    }

    public function test_admin_dashboard_includes_guest_active_member_and_published_announcement_summaries(): void
    {
        $this->seed(RolePermissionSeeder::class);
        config(['member-follow-ups.recognized_active_statuses'=>['active']]);
        $admin = User::factory()->create()->assignRole('Admin');
        $member = User::factory()->create();
        $status = \App\Models\MemberStatus::create(['code'=>'active','name'=>'Active']);
        $profile = \App\Models\MemberProfile::create([
            'user_id'=>$member->id,'first_name'=>'Active','last_name'=>'Member',
        ]);
        $profile->forceFill(['member_status_id'=>$status->id,'date_joined'=>'2026-11-01'])->save();
        \App\Models\VisitorProfile::create(['name'=>'New Guest','classification'=>'visiting_guest']);
        DB::table('announcements')->insert([
            'church_id'=>$admin->church_id,'created_by'=>$admin->id,'title'=>'Sunday Service',
            'body'=>'Join us this Sunday.','is_active'=>true,'published_at'=>now()->subDay(),
        ]);

        $this->actingAs($admin,'sanctum')->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('total_members',1)->assertJsonPath('total_guests',1)
            ->assertJsonPath('active_members.0.name','Active Member')
            ->assertJsonPath('announcements.0.title','Sunday Service');
    }
}
