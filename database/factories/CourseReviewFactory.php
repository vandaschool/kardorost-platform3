<?php

namespace Database\Factories;

use App\Models\Course;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class CourseReviewFactory extends Factory
{
    public function definition(): array
    {
        return ['course_id' => Course::factory(), 'user_id' => User::factory(), 'draft' => ['display_name' => 'نام نمایشی آزمایشی', 'rating' => 3, 'body' => 'این متن فقط برای آزمون نرم‌افزار است.']];
    }
}
