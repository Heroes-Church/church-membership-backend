<?php

namespace Database\Factories;

use App\Models\MemberProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MemberProfile> */
class MemberProfileFactory extends Factory
{
    public function definition(): array
    {
        return ['first_name' => $this->faker->firstName(), 'last_name' => $this->faker->lastName()];
    }
}
