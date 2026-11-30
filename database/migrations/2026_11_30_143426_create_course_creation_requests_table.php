<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_creation_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('initial_cohort_id')->unique()->constrained('cohorts')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('request_hash', 64)->unique();
            $table->string('payload_hash', 64);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('course_creation_requests')->exists()) {
            throw new RuntimeException('Course creation replay identities and first-cohort bindings must be preserved.');
        }
        Schema::dropIfExists('course_creation_requests');
    }
};
