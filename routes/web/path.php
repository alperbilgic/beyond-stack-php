<?php

declare(strict_types=1);

use App\Http\Controllers\PathController;
use App\Http\Controllers\StepController;
use Illuminate\Support\Facades\Route;

Route::middleware('learner')->group(function (): void {
    Route::get('/goals/{goal}/path', [PathController::class, 'show'])
        ->whereNumber('goal')
        ->name('path.show');

    Route::post('/steps/{step}/complete', [StepController::class, 'complete'])
        ->whereNumber('step')
        ->name('steps.complete');
});
