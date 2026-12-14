<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learning_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learning_path_id')->constrained()->cascadeOnDelete();
            // A step outlives its requirement, so completed work is never lost.
            $table->foreignId('goal_requirement_id')->nullable()->constrained()->nullOnDelete();
            $table->string('outcome_key');
            $table->string('skill_label');
            $table->string('title');
            $table->text('exercise');
            $table->text('rationale');
            $table->unsignedInteger('estimated_minutes');
            $table->text('completion_criterion');
            $table->string('status')->default('pending');
            $table->unsignedInteger('sort_order');
            $table->timestamp('completed_at')->nullable();
            $table->boolean('is_optional')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('learning_steps');
    }
};
