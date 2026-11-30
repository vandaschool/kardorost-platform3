<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourseReviewSubmission extends Model
{
    protected $guarded = [];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return ['definition' => 'encrypted:array', 'note' => 'encrypted', 'consented_at' => 'datetime', 'reviewed_at' => 'datetime', 'review_revision' => 'integer', 'course_review_id' => 'integer', 'enrollment_id' => 'integer', 'reviewed_by' => 'integer'];
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }
}
