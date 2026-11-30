<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_discount_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_id')->constrained()->restrictOnDelete();
            $table->string('code', 32)->unique();
            $table->unsignedInteger('max_uses');
            $table->unsignedInteger('per_user_limit');
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedInteger('current_version')->default(0);
            $table->boolean('enabled')->default(false);
            $table->json('draft')->nullable();
            $table->timestamps();
        });
        Schema::create('course_discount_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_discount_code_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->json('definition');
            $table->string('content_hash', 64);
            $table->foreignId('published_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('published_at');
            $table->timestamps();
            $table->unique(['course_discount_code_id', 'number'], 'course_discount_version_unique');
        });
        Schema::create('enrollment_discount_redemptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_discount_code_id')->constrained()->restrictOnDelete();
            $table->foreignId('course_discount_version_id')->constrained()->restrictOnDelete();
            $table->foreignId('enrollment_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('billing_version');
            $table->unsignedBigInteger('base_amount');
            $table->unsignedBigInteger('discount_amount');
            $table->unsignedBigInteger('final_amount');
            $table->json('quote_definition');
            $table->string('quote_hash', 64);
            $table->timestamp('held_until');
            $table->timestamps();
            $table->unique(['enrollment_id', 'billing_version'], 'enrollment_discount_quote_unique');
            $table->index(['course_discount_code_id', 'user_id'], 'enrollment_discount_usage_index');
        });
        Schema::table('enrollments', function (Blueprint $table): void {
            $table->foreignId('current_discount_redemption_id')->nullable()->constrained('enrollment_discount_redemptions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('course_discount_codes')->exists()) {
            throw new RuntimeException('Discount definitions and financial quote history must be preserved.');
        }
        Schema::table('enrollments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('current_discount_redemption_id');
        });
        Schema::dropIfExists('enrollment_discount_redemptions');
        Schema::dropIfExists('course_discount_versions');
        Schema::dropIfExists('course_discount_codes');
    }
};
