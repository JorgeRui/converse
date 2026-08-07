<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;
use Laravel\Package\Http\Controllers\HomeController;
use Laravel\Package\Http\Middleware\Authenticate;

Route::get('/hello', fn (): string => 'Hello World!');

Route::prefix('api')->group(function (): void {
    // Dashboard Routes...
    Route::get('/stats', fn (): JsonResponse => response()->json([
        'message' => 'success',
    ]));
});

// Catch-all Route...
Route::get('/{view?}', [HomeController::class, 'index'])
    ->middleware(Authenticate::class)
    ->where('view', '(.*)')
    ->name('laravel-package.index');
