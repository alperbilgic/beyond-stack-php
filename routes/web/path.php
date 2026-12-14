<?php

declare(strict_types=1);

use App\Http\Controllers\PathController;
use App\Http\Controllers\StepController;
use Illuminate\Support\Facades\Route;

// Limit ids to 18 digits so values beyond PHP_INT_MAX 404 instead of throwing TypeError.
$positiveIntId = '[1-9][0-9]{0,17}';

Route::middleware('learner')->group(function () use ($positiveIntId): void {
    Route::get('/goals/{goal}/path', [PathController::class, 'show'])
        ->where('goal', $positiveIntId)
        ->name('path.show');

    Route::post('/steps/{step}/complete', [StepController::class, 'complete'])
        ->where('step', $positiveIntId)
        ->name('steps.complete');
});
