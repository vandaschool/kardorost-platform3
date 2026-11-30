<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_management_states', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->timestamps();
        });
        Schema::create('organization_management_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_management_state_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->longText('before_definition');
            $table->longText('after_definition');
            $table->string('before_hash', 64);
            $table->string('after_hash', 64);
            $table->text('reason')->nullable();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('recorded_at');
            $table->timestamps();
            $table->unique(['organization_management_state_id', 'number'], 'organization_management_change_number_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('organization_management_states')->exists()) {
            throw new RuntimeException('Organization management history and private suspension reasons must be preserved.');
        }
        Schema::dropIfExists('organization_management_changes');
        Schema::dropIfExists('organization_management_states');
    }
};
