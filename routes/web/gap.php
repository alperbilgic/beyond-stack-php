<?php

declare(strict_types=1);

use App\Http\Controllers\GapController;
use Illuminate\Support\Facades\Route;

// Limit ids to 18 digits so values beyond PHP_INT_MAX 404 instead of throwing TypeError.
$positiveIntId = '[1-9][0-9]{0,17}';

Route::middleware('learner')->group(function () use ($positiveIntId): void {
    Route::get('/goals/{goal}/gap', [GapController::class, 'show'])
        ->where('goal', $positiveIntId)
        ->name('gap.show');

    Route::post('/goals/{goal}/path', [GapController::class, 'buildPath'])
        ->where('goal', $positiveIntId)
        ->name('path.build');

    Route::post('/goals/{goal}/gap/known', [GapController::class, 'markKnown'])
        ->where('goal', $positiveIntId)
        ->name('gap.known');

    Route::post('/goals/{goal}/gap/targets', [GapController::class, 'addTarget'])
        ->where('goal', $positiveIntId)
        ->name('gap.targets.store');

    Route::post('/goals/{goal}/gap/narrow', [GapController::class, 'narrow'])
        ->where('goal', $positiveIntId)
        ->name('gap.narrow');

    Route::post('/goals/{goal}/gap/requirements/{requirement}/exclude', [GapController::class, 'exclude'])
        ->where(['goal' => $positiveIntId, 'requirement' => $positiveIntId])
        ->name('gap.exclude');

    Route::post('/goals/{goal}/gap/requirements/{requirement}/restore', [GapController::class, 'restore'])
        ->where(['goal' => $positiveIntId, 'requirement' => $positiveIntId])
        ->name('gap.restore');

    Route::post('/goals/{goal}/gap/requirements/{requirement}/clarify', [GapController::class, 'clarify'])
        ->where(['goal' => $positiveIntId, 'requirement' => $positiveIntId])
        ->name('gap.clarify');
});
