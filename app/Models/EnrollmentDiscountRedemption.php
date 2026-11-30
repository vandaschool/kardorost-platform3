<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EnrollmentDiscountRedemption extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['course_discount_code_id' => 'integer', 'course_discount_version_id' => 'integer', 'enrollment_id' => 'integer', 'user_id' => 'integer', 'billing_version' => 'integer', 'base_amount' => 'integer', 'discount_amount' => 'integer', 'final_amount' => 'integer', 'quote_definition' => 'array', 'held_until' => 'datetime'];
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    public function code(): BelongsTo
    {
        return $this->belongsTo(CourseDiscountCode::class, 'course_discount_code_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(CourseDiscountVersion::class, 'course_discount_version_id');
    }
}
