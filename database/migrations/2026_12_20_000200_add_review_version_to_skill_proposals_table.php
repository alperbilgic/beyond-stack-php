<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Counts the changes to what a reviewer is deciding on (rename and reopen), so
 * a review form shown before such a change is rejected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('skill_proposals', function (Blueprint $table) {
            $table->unsignedInteger('review_version')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('skill_proposals', function (Blueprint $table) {
            $table->dropColumn('review_version');
        });
    }
};
