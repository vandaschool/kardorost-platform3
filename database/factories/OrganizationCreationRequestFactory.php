<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class OrganizationCreationRequestFactory extends Factory
{
    public function definition(): array
    {
        return ['organization_id' => Organization::factory(), 'actor_id' => User::factory(), 'manager_id' => User::factory(), 'request_hash' => hash('sha256', (string) Str::uuid()), 'payload_hash' => hash('sha256', 'Software-only creation fixture '.Str::uuid())];
    }
}
