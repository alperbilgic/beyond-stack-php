<?php

declare(strict_types=1);

use App\Http\Controllers\GoalEditController;
use App\Http\Controllers\RevisionController;
use Illuminate\Support\Facades\Route;

// Limit ids to 18 digits so values beyond PHP_INT_MAX 404 instead of throwing TypeError.
$positiveIntId = '[1-9][0-9]{0,17}';

Route::middleware('learner')->group(function () use ($positiveIntId): void {
    Route::post('/goals/{goal}/path/retry', [RevisionController::class, 'retry'])
        ->where('goal', $positiveIntId)
        ->name('path.retry');

    Route::get('/goals/{goal}/revision', [RevisionController::class, 'preview'])
        ->where('goal', $positiveIntId)
        ->name('revision.preview');

    Route::post('/goals/{goal}/revision', [RevisionController::class, 'apply'])
        ->where('goal', $positiveIntId)
        ->name('revision.apply');

    Route::get('/goals/{goal}/edit', [GoalEditController::class, 'edit'])
        ->where('goal', $positiveIntId)
        ->name('goals.edit');

    Route::put('/goals/{goal}', [GoalEditController::class, 'update'])
        ->where('goal', $positiveIntId)
        ->name('goals.update');
});
