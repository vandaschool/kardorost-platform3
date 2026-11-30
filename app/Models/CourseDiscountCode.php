<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CourseDiscountCode extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $attributes = ['revision' => 1, 'current_version' => 0, 'enabled' => false];

    protected function casts(): array
    {
        return ['course_id' => 'integer', 'max_uses' => 'integer', 'per_user_limit' => 'integer', 'revision' => 'integer', 'current_version' => 'integer', 'enabled' => 'boolean', 'draft' => 'array'];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(CourseDiscountVersion::class);
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(EnrollmentDiscountRedemption::class);
    }
}
