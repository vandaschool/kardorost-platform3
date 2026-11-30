<?php

namespace Database\Factories;

use App\Models\Cohort;
use App\Models\Course;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class CourseCreationRequestFactory extends Factory
{
    public function definition(): array
    {
        return ['course_id' => Course::factory(), 'initial_cohort_id' => fn (array $attributes) => Cohort::factory()->create(['course_id' => $attributes['course_id']])->id, 'actor_id' => User::factory(), 'request_hash' => hash('sha256', (string) Str::uuid()), 'payload_hash' => hash('sha256', 'Software-only course creation '.Str::uuid())];
    }
}
