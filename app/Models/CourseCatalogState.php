<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CourseCatalogState extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['course_id' => 'integer', 'revision' => 'integer'];
    }

    public function changes(): HasMany
    {
        return $this->hasMany(CourseCatalogChange::class);
    }
}
