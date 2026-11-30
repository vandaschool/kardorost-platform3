<?php

namespace Database\Factories;

use App\Models\Course;
use Illuminate\Database\Eloquent\Factories\Factory;

class CourseCoachStateFactory extends Factory
{
    public function definition(): array
    {
        return ['course_id' => Course::factory(), 'revision' => 0, 'last_request_hash' => null];
    }
}
