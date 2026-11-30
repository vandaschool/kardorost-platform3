<?php

namespace Database\Factories;

use App\Models\Course;
use Illuminate\Database\Eloquent\Factories\Factory;

class CourseDiscountCodeFactory extends Factory
{
    public function definition(): array
    {
        return ['course_id' => Course::factory(), 'code' => 'TEST-'.strtoupper(fake()->unique()->bothify('???#####')), 'max_uses' => 10, 'per_user_limit' => 1, 'draft' => ['kind' => 'fixed', 'value' => 10000, 'opens_at' => null, 'closes_at' => null]];
    }
}
