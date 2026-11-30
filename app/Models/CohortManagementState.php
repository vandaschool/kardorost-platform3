<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CohortManagementState extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['creation_key_hash', 'creation_payload_hash'];

    protected function casts(): array
    {
        return ['cohort_id' => 'integer', 'revision' => 'integer'];
    }

    public function changes(): HasMany
    {
        return $this->hasMany(CohortManagementChange::class);
    }
}
