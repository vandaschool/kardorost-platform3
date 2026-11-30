<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CourseFaq extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['draft'];

    protected $attributes = ['revision' => 1, 'current_version' => 0, 'available' => false];

    protected function casts(): array
    {
        return ['course_id' => 'integer', 'revision' => 'integer', 'current_version' => 'integer', 'available' => 'boolean', 'draft' => 'encrypted:array'];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function publications(): HasMany
    {
        return $this->hasMany(CourseFaqPublication::class);
    }

    public function withdrawals(): HasMany
    {
        return $this->hasMany(CourseFaqWithdrawal::class);
    }
}
