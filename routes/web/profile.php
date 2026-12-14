<?php

declare(strict_types=1);

use App\Http\Controllers\CvImportController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProfileDraftController;
use Illuminate\Support\Facades\Route;

Route::middleware('learner')->group(function (): void {
    Route::get('/profile/import', [CvImportController::class, 'create'])->name('profile.import');
    Route::post('/profile/import', [CvImportController::class, 'store'])->name('profile.import.store');

    Route::get('/profile/draft', [ProfileDraftController::class, 'show'])->name('profile.draft');
    Route::put('/profile/draft', [ProfileDraftController::class, 'update'])->name('profile.draft.update');
    Route::post('/profile/draft/confirm', [ProfileDraftController::class, 'confirm'])->name('profile.draft.confirm');

    Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');
    Route::post('/profile/skills', [ProfileController::class, 'store'])->name('profile.skills.store');

    // Limit ids to 18 digits so values beyond PHP_INT_MAX 404 instead of throwing TypeError.
    // The id is resolved inside the current learner's skills, never globally.
    Route::put('/profile/skills/{learnerSkill}', [ProfileController::class, 'update'])
        ->where('learnerSkill', '[1-9][0-9]{0,17}')
        ->name('profile.skills.update');
    Route::delete('/profile/skills/{learnerSkill}', [ProfileController::class, 'destroy'])
        ->where('learnerSkill', '[1-9][0-9]{0,17}')
        ->name('profile.skills.destroy');
});
