<?php

declare(strict_types=1);

use App\Http\Controllers\ProposalController;
use App\Http\Controllers\ReviewController;
use Illuminate\Support\Facades\Route;

// Limit ids to 18 digits so values beyond PHP_INT_MAX 404 instead of throwing TypeError.
$positiveIntId = '[1-9][0-9]{0,17}';

Route::middleware('learner')->group(function () use ($positiveIntId): void {
    Route::get('/proposals', [ProposalController::class, 'index'])->name('proposals.index');
    Route::post('/proposals', [ProposalController::class, 'store'])->name('proposals.store');

    Route::patch('/proposals/{proposal}', [ProposalController::class, 'update'])
        ->where('proposal', $positiveIntId)
        ->name('proposals.update');

    Route::delete('/proposals/{proposal}', [ProposalController::class, 'destroy'])
        ->where('proposal', $positiveIntId)
        ->name('proposals.destroy');
});

// The designated reviewer's queue: no learner needed and no RBAC (D3).
Route::get('/review', [ReviewController::class, 'index'])->name('review.index');

Route::post('/review/{proposal}/approve', [ReviewController::class, 'approve'])
    ->where('proposal', $positiveIntId)
    ->name('review.approve');

Route::post('/review/{proposal}/match', [ReviewController::class, 'match'])
    ->where('proposal', $positiveIntId)
    ->name('review.match');

Route::post('/review/{proposal}/decline', [ReviewController::class, 'decline'])
    ->where('proposal', $positiveIntId)
    ->name('review.decline');
