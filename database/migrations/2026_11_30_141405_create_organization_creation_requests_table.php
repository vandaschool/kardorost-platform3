<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_creation_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('manager_id')->constrained('users')->restrictOnDelete();
            $table->string('request_hash', 64)->unique();
            $table->string('payload_hash', 64);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('organization_creation_requests')->exists()) {
            throw new RuntimeException('Organization creation replay identities must be preserved.');
        }
        Schema::dropIfExists('organization_creation_requests');
    }
};
