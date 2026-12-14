<?php

declare(strict_types=1);

use App\Http\Controllers\LearnerController;
use App\Http\Controllers\LlmOutageController;
use Illuminate\Support\Facades\Route;

Route::get('/learners', [LearnerController::class, 'index'])->name('learners.index');
Route::post('/learners', [LearnerController::class, 'store'])->name('learners.store');
Route::post('/learners/{learner}/switch', [LearnerController::class, 'switch'])->name('learners.switch');

// Not a learners.* route, so it needs a selected learner like every other route.
Route::post('/llm/outage', LlmOutageController::class)->middleware('learner')->name('llm.outage');
