<?php

namespace Database\Factories;

use App\Models\Ministry;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Ministry> */
class MinistryFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => 'Fictional Ministry '.$this->faker->unique()->uuid(), 'is_active' => true];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
