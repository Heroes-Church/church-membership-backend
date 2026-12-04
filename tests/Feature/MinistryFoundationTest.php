<?php

namespace Tests\Feature;

use App\Models\Church;
use App\Models\MemberProfile;
use App\Models\Ministry;
use App\Models\MinistryInterest;
use App\Models\MinistryMember;
use App\Support\CurrentChurch;
use Database\Seeders\MinistryDemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class MinistryFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_seeder_is_idempotent_and_creates_no_accounts(): void
    {
        $this->seed(MinistryDemoSeeder::class);
        $this->seed(MinistryDemoSeeder::class);
        $this->assertDatabaseCount('ministries', 10);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('members', 0);

        $expected = [
            'Engage', 'Membership', 'Serves', 'Gathers', 'HOST',
            'Create', 'Tech', 'Little Heroes', 'Youth Ministry', 'Heroes Social',
        ];
        $this->assertEqualsCanonicalizing(
            $expected,
            Ministry::query()->where('church_id', app(CurrentChurch::class)->id())->pluck('name')->all()
        );
        $this->assertSame(10, Ministry::active()->count());
    }

    public function test_names_are_unique_within_each_church(): void
    {
        Ministry::factory()->create(['name' => 'Fictional Team']);
        $other = Church::create(['name' => 'Fictional Other Church', 'slug' => 'ministry-fixture-other']);
        $other->ministries()->create(['name' => 'Fictional Team']);
        $this->assertSame(1, Ministry::query()->count());
        $this->expectException(UniqueConstraintViolationException::class);
        Ministry::factory()->create(['name' => 'Fictional Team']);
    }

    public function test_demo_seeder_honors_configured_church_and_preserves_existing_ministries(): void
    {
        $church = Church::create(['name' => 'Other Church', 'slug' => 'demo-target']);
        config(['church.default_slug' => $church->slug]);
        $ministry = $church->ministries()->create(['name' => 'Engage', 'description' => 'Keep this', 'is_active' => false]);
        $this->seed(MinistryDemoSeeder::class);
        $this->seed(MinistryDemoSeeder::class);
        $this->assertSame(10, $church->ministries()->count());
        $this->assertSame('Keep this', $ministry->fresh()->description);
        $this->assertFalse($ministry->fresh()->is_active);
    }

    public function test_demo_seeder_rejects_missing_church(): void
    {
        config(['church.default_slug' => 'missing-demo-church']);
        $this->expectExceptionMessage('Configure church.default_slug');
        $this->seed(MinistryDemoSeeder::class);
    }

    public function test_participation_can_recur_across_dates_and_span_multiple_ministries(): void
    {
        $first = MinistryMember::factory()->create(['joined_at' => '2025-01-01', 'left_at' => '2025-03-01']);
        $member = $first->memberProfile;
        $status = $member->member_status_id;
        $rejoined = $member->ministryParticipations()->create([
            'ministry_id' => $first->ministry_id, 'joined_at' => '2025-04-01', 'role' => 'Volunteer',
        ]);
        $second = Ministry::factory()->create();
        $second->participations()->create(['member_id' => $member->id, 'joined_at' => '2025-05-01']);

        $this->assertTrue($rejoined->ministry->is($first->ministry));
        $this->assertSame(2, $member->ministryParticipations()->active()->count());
        $this->assertSame('2025-03-01', $member->ministryParticipations()->inactive()->sole()->left_at->toDateString());
        $this->assertSame($status, $member->fresh()->member_status_id);

        $first->ministry->update(['is_active' => false]);
        $this->assertTrue(Ministry::inactive()->sole()->is($first->ministry));
        $this->assertDatabaseCount('member_ministries', 3);
    }

    public function test_database_rejects_duplicate_active_participation(): void
    {
        $assignment = MinistryMember::factory()->create();
        $this->expectException(UniqueConstraintViolationException::class);
        MinistryMember::factory()->create($assignment->only(['member_id', 'ministry_id']));
    }

    public function test_accepted_interest_preserves_member_status_and_creates_no_participation(): void
    {
        $interest = MinistryInterest::factory()->create();
        $member = $interest->memberProfile;
        $status = $member->member_status_id;
        $interest->update(['status' => 'accepted']);
        $this->assertTrue($interest->ministry->interests()->sole()->is($interest));
        $this->assertSame('accepted', $member->ministryInterests()->sole()->status);
        $this->assertSame($status, $member->fresh()->member_status_id);
        $this->assertDatabaseCount('member_ministries', 0);
    }

    public function test_database_rejects_cross_church_relationships(): void
    {
        $other = Church::create(['name' => 'Fictional Other Church', 'slug' => 'ministry-fk-other']);
        $foreign = $other->ministries()->create(['name' => 'Fictional Team']);
        $local = MemberProfile::factory()->create();
        $this->assertNull(Ministry::find($foreign->id));
        $this->expectException(QueryException::class);
        $local->ministryInterests()->create(['ministry_id' => $foreign->id, 'expressed_at' => today()]);
    }

    public function test_database_restricts_deletion_of_historical_participation_parents(): void
    {
        $left = MinistryMember::factory()->create(['joined_at' => '2025-01-01', 'left_at' => '2025-02-01']);
        $this->expectException(QueryException::class);
        $left->memberProfile->delete();
    }
}
