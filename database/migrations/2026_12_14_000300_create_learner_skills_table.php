<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learner_skills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('skill_id')->nullable()->index();
            $table->foreign('skill_id')->references('id')->on('skills')->nullOnDelete();
            $table->string('custom_name')->nullable();
            $table->string('level')->default('unknown');
            $table->string('intent');
            $table->text('evidence_note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('learner_skills');
    }
};
