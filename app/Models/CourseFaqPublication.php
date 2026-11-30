<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourseFaqPublication extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['course_faq_id' => 'integer', 'number' => 'integer', 'definition' => 'array', 'published_at' => 'datetime'];
    }

    public function faq(): BelongsTo
    {
        return $this->belongsTo(CourseFaq::class, 'course_faq_id');
    }
}
