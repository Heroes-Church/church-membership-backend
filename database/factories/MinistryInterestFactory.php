<?php

namespace Database\Factories;

use App\Models\MemberProfile;
use App\Models\Ministry;
use App\Models\MinistryInterest;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MinistryInterest> */
class MinistryInterestFactory extends Factory
{
    public function definition(): array
    {
        return [
            'ministry_id' => Ministry::factory(),
            'member_id' => MemberProfile::factory(),
            'status' => 'pending',
            'expressed_at' => today(),
        ];
    }
}
