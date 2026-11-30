<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CourseReviewWithdrawal extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['reason' => 'encrypted', 'review_revision' => 'integer', 'actor_id' => 'integer'];
    }
}
