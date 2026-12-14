<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->text('raw_input');
            // Empty until a suggestion is accepted or the learner writes the outcome.
            $table->text('agreed_outcome')->nullable();
            $table->text('scope_notes')->nullable();
            $table->string('goal_type');
            $table->string('status')->default('draft');
            $table->string('interpretation_mode')->nullable();
            $table->string('fallback_reason')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goals');
    }
};
