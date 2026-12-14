<?php

declare(strict_types=1);

use App\Http\Controllers\GoalController;
use Illuminate\Support\Facades\Route;

// Limit ids to 18 digits so values beyond PHP_INT_MAX 404 instead of throwing TypeError.
$positiveIntId = '[1-9][0-9]{0,17}';

Route::middleware('learner')->group(function () use ($positiveIntId): void {
    Route::get('/goals/new', [GoalController::class, 'create'])->name('goals.create');
    Route::post('/goals/skills', [GoalController::class, 'storeSkills'])->name('goals.store-skills');
    Route::post('/goals/describe', [GoalController::class, 'storeDescription'])->name('goals.store-description');

    Route::get('/goals/{goal}/outcome', [GoalController::class, 'outcome'])
        ->where('goal', $positiveIntId)
        ->name('goals.outcome');

    Route::put('/goals/{goal}/outcome', [GoalController::class, 'updateOutcome'])
        ->where('goal', $positiveIntId)
        ->name('goals.outcome.update');
});
