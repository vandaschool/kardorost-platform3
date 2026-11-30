<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_faqs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedInteger('current_version')->default(0);
            $table->boolean('available')->default(false);
            $table->longText('draft');
            $table->timestamps();
        });
        Schema::create('course_faq_publications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_faq_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->json('definition');
            $table->string('content_hash', 64);
            $table->foreignId('published_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('published_at');
            $table->timestamps();
            $table->unique(['course_faq_id', 'number'], 'course_faq_publication_unique');
        });
        Schema::create('course_faq_withdrawals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_faq_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('faq_revision');
            $table->unsignedInteger('public_version');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->timestamps();
            $table->unique(['course_faq_id', 'faq_revision'], 'course_faq_withdrawal_revision_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('course_faqs')->exists()) {
            throw new RuntimeException('Course FAQ drafts, publication and withdrawal history must be preserved.');
        }
        Schema::dropIfExists('course_faq_withdrawals');
        Schema::dropIfExists('course_faq_publications');
        Schema::dropIfExists('course_faqs');
    }
};
