<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OrganizationCreationRequest extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['request_hash', 'payload_hash'];

    protected function casts(): array
    {
        return ['organization_id' => 'integer', 'actor_id' => 'integer', 'manager_id' => 'integer'];
    }
}
