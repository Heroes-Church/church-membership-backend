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
}
