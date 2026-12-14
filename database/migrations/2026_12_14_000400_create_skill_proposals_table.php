<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('skill_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->string('proposed_name');
            $table->string('intent');
            $table->string('status')->default('pending')->index();
            $table->unsignedInteger('resolved_skill_id')->nullable()->index();
            $table->foreign('resolved_skill_id')->references('id')->on('skills')->nullOnDelete();
            $table->text('reviewer_reason')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('skill_proposals');
    }
};
