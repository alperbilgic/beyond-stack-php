<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('skills', function (Blueprint $table) {
            // Keeps the ids from skills.json; a row without an id takes the next one above the maximum.
            $table->increments('id');
            $table->string('name');
            $table->unsignedInteger('parent_id')->nullable()->index();
            $table->boolean('is_catalog')->default(true);
            $table->timestamps();

            $table->foreign('parent_id')->references('id')->on('skills')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('skills');
    }
};
