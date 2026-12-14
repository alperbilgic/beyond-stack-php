<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The ordered micro-steps of a learning step. Add-only: existing rows keep
 * null, which reads as no instructions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learning_steps', function (Blueprint $table) {
            $table->json('instructions')->nullable()->after('completion_criterion');
        });
    }

    public function down(): void
    {
        Schema::table('learning_steps', function (Blueprint $table) {
            $table->dropColumn('instructions');
        });
    }
};
