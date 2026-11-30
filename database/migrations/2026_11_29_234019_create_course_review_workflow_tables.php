<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->longText('draft');
            $table->unsignedInteger('revision')->default(1);
            $table->string('state', 20)->default('draft');
            $table->boolean('public_enabled')->default(false);
            $table->unsignedInteger('current_version')->default(0);
            $table->timestamp('public_published_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'course_id'], 'course_review_owner_course_unique');
            $table->index(['course_id', 'public_enabled', 'id']);
        });
        Schema::create('course_review_submissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_review_id')->constrained()->restrictOnDelete();
            $table->foreignId('enrollment_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('review_revision');
            $table->longText('definition');
            $table->string('definition_hash', 64);
            $table->timestamp('consented_at');
            $table->string('status', 20)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->unique(['course_review_id', 'review_revision'], 'course_review_submission_revision_unique');
        });
        Schema::create('course_review_publications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_review_id')->constrained()->restrictOnDelete();
            $table->foreignId('course_review_submission_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->longText('definition');
            $table->string('definition_hash', 64);
            $table->timestamp('consented_at');
            $table->foreignId('published_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('published_at');
            $table->timestamps();
            $table->unique('course_review_submission_id', 'course_review_publication_submission_unique');
            $table->unique(['course_review_id', 'number'], 'course_review_publication_number_unique');
        });
        Schema::create('course_review_withdrawals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_review_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('review_revision');
            $table->text('reason');
            $table->timestamps();
            $table->unique(['course_review_id', 'review_revision'], 'course_review_withdrawal_revision_unique');
        });
        Schema::table('course_reviews', function (Blueprint $table): void {
            $table->foreignId('current_publication_id')->nullable()->constrained('course_review_publications')->restrictOnDelete();
            $table->foreignId('latest_submission_id')->nullable()->constrained('course_review_submissions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('course_reviews')->exists()) {
            throw new RuntimeException('Course review drafts, consent and immutable publication history must be preserved.');
        }
        Schema::table('course_reviews', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('current_publication_id');
            $table->dropConstrainedForeignId('latest_submission_id');
        });
        Schema::dropIfExists('course_review_withdrawals');
        Schema::dropIfExists('course_review_publications');
        Schema::dropIfExists('course_review_submissions');
        Schema::dropIfExists('course_reviews');
    }
};
