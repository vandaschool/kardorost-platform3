<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourseDiscountVersion extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['course_discount_code_id' => 'integer', 'number' => 'integer', 'definition' => 'array', 'published_at' => 'datetime'];
    }

    public function code(): BelongsTo
    {
        return $this->belongsTo(CourseDiscountCode::class, 'course_discount_code_id');
    }
}
