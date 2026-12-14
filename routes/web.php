<?php

declare(strict_types=1);

use App\Http\Controllers\HomeController;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->middleware('learner')->name('home');

// Each feature owns one route file in routes/web/, loaded in sorted order (D17).
$featureRouteFiles = glob(__DIR__.'/web/*.php') ?: [];
sort($featureRouteFiles);

foreach ($featureRouteFiles as $file) {
    require $file;
}
