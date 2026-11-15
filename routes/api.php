<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\ListingController;
use App\Http\Controllers\Api\MyListingController;
use Illuminate\Support\Facades\Route;

/*
| Rezlify API. Every route here is prefixed with /api.
*/

Route::get('/health', fn () => ['status' => 'ok', 'time' => now()->toIso8601String()]);

/* ---------------------------------- auth ---------------------------------- */

Route::prefix('auth')->group(function () {
    Route::middleware('throttle:auth')->group(function () {
        Route::post('/register', [AuthController::class, 'register']);
        Route::post('/login', [AuthController::class, 'login']);
        Route::post('/google', [AuthController::class, 'google']);
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
    });
});

/* --------------------------------- public --------------------------------- */

Route::middleware('throttle:api')->group(function () {
    Route::get('/catalog/categories', [CatalogController::class, 'categories']);
    Route::get('/catalog/locations', [CatalogController::class, 'locations']);

    Route::get('/listings', [ListingController::class, 'index']);
    Route::get('/listings/{id}', [ListingController::class, 'show'])->where('id', '[0-9A-Za-z]{26}');
});

/* ------------------------------ signed in only ----------------------------- */

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::post('/listings', [ListingController::class, 'store'])->middleware('throttle:post-ad');

    Route::get('/me/listings', [MyListingController::class, 'index']);
    Route::patch('/me/listings/{id}', [MyListingController::class, 'update']);
    Route::delete('/me/listings/{id}', [MyListingController::class, 'destroy']);
});
