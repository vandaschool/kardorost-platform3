<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CourseReview extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $attributes = ['revision' => 1, 'state' => 'draft', 'public_enabled' => false, 'current_version' => 0];

    protected function casts(): array
    {
        return ['draft' => 'encrypted:array', 'revision' => 'integer', 'current_version' => 'integer', 'public_enabled' => 'boolean', 'public_published_at' => 'datetime', 'course_id' => 'integer', 'user_id' => 'integer', 'current_publication_id' => 'integer', 'latest_submission_id' => 'integer'];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function currentPublication(): BelongsTo
    {
        return $this->belongsTo(CourseReviewPublication::class, 'current_publication_id');
    }

    public function latestSubmission(): BelongsTo
    {
        return $this->belongsTo(CourseReviewSubmission::class, 'latest_submission_id');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(CourseReviewSubmission::class);
    }

    public function publications(): HasMany
    {
        return $this->hasMany(CourseReviewPublication::class);
    }

    public function withdrawals(): HasMany
    {
        return $this->hasMany(CourseReviewWithdrawal::class);
    }
}
