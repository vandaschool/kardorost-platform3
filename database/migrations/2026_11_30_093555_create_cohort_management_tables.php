<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cohort_management_states', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cohort_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->string('creation_key_hash', 64)->nullable()->unique();
            $table->string('creation_payload_hash', 64)->nullable();
            $table->timestamps();
        });
        Schema::create('cohort_management_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cohort_management_state_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->string('action', 20);
            $table->longText('before_definition')->nullable();
            $table->longText('after_definition');
            $table->string('before_hash', 64)->nullable();
            $table->string('after_hash', 64);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('recorded_at');
            $table->timestamps();
            $table->unique(['cohort_management_state_id', 'number'], 'cohort_management_change_number_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('cohort_management_states')->exists()) {
            throw new RuntimeException('Cohort creation and editing history must be preserved.');
        }
        Schema::dropIfExists('cohort_management_changes');
        Schema::dropIfExists('cohort_management_states');
    }
};
