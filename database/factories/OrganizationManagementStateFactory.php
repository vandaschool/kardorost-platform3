<?php

namespace Database\Factories;

use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

class OrganizationManagementStateFactory extends Factory
{
    public function definition(): array
    {
        return ['organization_id' => Organization::factory(), 'revision' => 0];
    }
}
