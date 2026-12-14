<?php

declare(strict_types=1);

use App\Http\Controllers\BudgetController;
use Illuminate\Support\Facades\Route;

Route::middleware('learner')->group(function (): void {
    Route::put('/settings/budget', [BudgetController::class, 'update'])
        ->name('budget.update');
});
