<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrganizationManagementChange extends Model
{
    protected $guarded = [];

    protected $hidden = ['before_definition', 'after_definition', 'reason'];

    protected function casts(): array
    {
        return ['organization_management_state_id' => 'integer', 'number' => 'integer', 'before_definition' => 'encrypted:array', 'after_definition' => 'encrypted:array', 'reason' => 'encrypted', 'recorded_at' => 'datetime'];
    }
}
