<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CohortManagementChange extends Model
{
    protected $guarded = [];

    protected $hidden = ['before_definition', 'after_definition'];

    protected function casts(): array
    {
        return ['cohort_management_state_id' => 'integer', 'number' => 'integer', 'before_definition' => 'encrypted:array', 'after_definition' => 'encrypted:array', 'recorded_at' => 'datetime'];
    }
}
