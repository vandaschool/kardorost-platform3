<?php

namespace Database\Factories;

use App\Models\Course;
use Illuminate\Database\Eloquent\Factories\Factory;

class CourseFaqFactory extends Factory
{
    public function definition(): array
    {
        return ['course_id' => Course::factory(), 'draft' => [['question' => 'پرسش صرفاً آزمایشی نرم‌افزار', 'answer' => 'پاسخ صرفاً آزمایشی، بدون اطلاعات واقعی دوره.']]];
    }
}
