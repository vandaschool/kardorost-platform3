<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourseReviewPublication extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['definition' => 'encrypted:array', 'number' => 'integer', 'consented_at' => 'datetime', 'published_at' => 'datetime', 'course_review_id' => 'integer', 'course_review_submission_id' => 'integer', 'published_by' => 'integer'];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(CourseReviewSubmission::class, 'course_review_submission_id');
    }
}
