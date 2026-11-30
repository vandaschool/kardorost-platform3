<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_coach_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedInteger('revision')->default(0);
            $table->char('last_request_hash', 64)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('course_coach_states')->exists()) {
            throw new RuntimeException('Course coach assignment revisions must be preserved.');
        }
        Schema::dropIfExists('course_coach_states');
    }
};
