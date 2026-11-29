<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['discussion_posts', 'discussion_post_revisions'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignId('parent_post_id')->nullable()->constrained('discussion_posts')->restrictOnDelete();
                $table->index('parent_post_id');
            });
        }
    }

    public function down(): void
    {
        foreach (['discussion_post_revisions', 'discussion_posts'] as $name) {
            if (DB::table($name)->whereNotNull('parent_post_id')->exists()) {
                throw new RuntimeException('Nested reply references must be preserved; rollback is refused.');
            }
        }
        foreach (['discussion_post_revisions', 'discussion_posts'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropIndex(['parent_post_id']);
                $table->dropConstrainedForeignId('parent_post_id');
            });
        }
    }
};
