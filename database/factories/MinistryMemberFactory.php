<?php

namespace Database\Factories;

use App\Models\MemberProfile;
use App\Models\Ministry;
use App\Models\MinistryMember;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MinistryMember> */
class MinistryMemberFactory extends Factory
{
    public function definition(): array
    {
        return [
            'ministry_id' => Ministry::factory(),
            'member_id' => MemberProfile::factory(),
            'joined_at' => today(),
        ];
    }
}
