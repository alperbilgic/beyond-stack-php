<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goal_requirements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goal_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('skill_id')->nullable()->index();
            $table->foreign('skill_id')->references('id')->on('skills')->nullOnDelete();
            $table->foreignId('skill_proposal_id')->nullable()->constrained()->nullOnDelete();
            $table->string('custom_skill_name')->nullable();
            $table->string('capability_key');
            $table->string('source');
            $table->string('required_level');
            $table->text('reason');
            $table->string('gap_status');
            $table->text('skip_reason')->nullable();
            $table->text('clarification_question')->nullable();
            $table->text('clarification_answer')->nullable();
            $table->boolean('is_essential')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goal_requirements');
    }
};
