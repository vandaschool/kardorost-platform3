<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CourseCreationRequest extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['request_hash', 'payload_hash'];

    protected function casts(): array
    {
        return ['course_id' => 'integer', 'initial_cohort_id' => 'integer', 'actor_id' => 'integer'];
    }
}
