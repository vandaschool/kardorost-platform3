<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_catalog_states', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->timestamps();
        });
        Schema::create('course_catalog_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_catalog_state_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->longText('before_definition');
            $table->longText('after_definition');
            $table->string('before_hash', 64);
            $table->string('after_hash', 64);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('recorded_at');
            $table->timestamps();
            $table->unique(['course_catalog_state_id', 'number'], 'course_catalog_change_number_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('course_catalog_states')->exists()) {
            throw new RuntimeException('Course catalogue edit history must be preserved.');
        }
        Schema::dropIfExists('course_catalog_changes');
        Schema::dropIfExists('course_catalog_states');
    }
};
