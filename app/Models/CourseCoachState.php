<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CourseCoachState extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['course_id' => 'integer', 'revision' => 'integer'];
    }
}
