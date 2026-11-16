<?php

use App\Http\Controllers\Api\Admin\ListingModerationController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CallController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\ListingController;
use App\Http\Controllers\Api\MyListingController;
use App\Http\Controllers\Api\VerificationController;
use App\Http\Middleware\EnsureStaff;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;

/*
| Rezlify API. Every route here is prefixed with /api.
*/

Route::get('/health', fn () => ['status' => 'ok', 'time' => now()->toIso8601String()]);

/* ------------------------- live updates (Reverb) ------------------------- */

// POST /api/broadcasting/auth: lets a signed-in browser listen to its own chats (rules in routes/channels.php).
Broadcast::routes(['middleware' => ['auth:sanctum']]);
require_once base_path('routes/channels.php');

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
    Route::get('/listings/shelves', [ListingController::class, 'shelves']);
    Route::get('/listings/{id}', [ListingController::class, 'show'])->where('id', '[0-9A-Za-z]{26}');
});

/* ------------------------------ signed in only ----------------------------- */

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::post('/listings', [ListingController::class, 'store'])->middleware('throttle:post-ad');

    Route::get('/me/listings', [MyListingController::class, 'index']);
    Route::patch('/me/listings/{id}', [MyListingController::class, 'update']);
    Route::delete('/me/listings/{id}', [MyListingController::class, 'destroy']);

    // Chat
    Route::get('/conversations', [ChatController::class, 'index']);
    Route::get('/conversations/unread-count', [ChatController::class, 'unreadCount']);
    Route::get('/conversations/{id}', [ChatController::class, 'show'])->whereNumber('id');
    Route::post('/conversations/{id}/read', [ChatController::class, 'read'])->whereNumber('id');
    Route::middleware('throttle:chat')->group(function () {
        Route::post('/conversations', [ChatController::class, 'start']);
        Route::post('/conversations/{id}/messages', [ChatController::class, 'send'])->whereNumber('id');
    });
    Route::delete('/conversations/{id}/messages/{messageId}', [ChatController::class, 'destroy'])->whereNumber(['id', 'messageId']);

    // Seller verification (BVN/NIN + selfie, then a bank account in the same name)
    Route::get('/verification', [VerificationController::class, 'status']);
    Route::get('/verification/banks', [VerificationController::class, 'banks']);
    Route::post('/verification/identity', [VerificationController::class, 'identity'])->middleware('throttle:verify');
    Route::post('/verification/account/lookup', [VerificationController::class, 'lookup'])->middleware('throttle:verify-lookup');
    Route::post('/verification/account', [VerificationController::class, 'account'])->middleware('throttle:verify');

    // Voice calls
    Route::get('/calls/ice', [CallController::class, 'ice']);
    Route::get('/calls/{id}', [CallController::class, 'show'])->whereNumber('id');
    Route::post('/conversations/{id}/calls', [CallController::class, 'start'])->whereNumber('id')->middleware('throttle:calls');
    Route::post('/calls/{id}/accept', [CallController::class, 'accept'])->whereNumber('id');
    Route::post('/calls/{id}/decline', [CallController::class, 'decline'])->whereNumber('id');
    Route::post('/calls/{id}/end', [CallController::class, 'end'])->whereNumber('id');

    Route::post('/users/{id}/block', [ChatController::class, 'block']);
    Route::delete('/users/{id}/block', [ChatController::class, 'unblock']);
});

/* --------------------------- moderators and admins --------------------------- */

Route::prefix('admin')->middleware(['auth:sanctum', EnsureStaff::class, 'throttle:api'])->group(function () {
    Route::get('/listings', [ListingModerationController::class, 'index']);
    Route::get('/listings/{id}/history', [ListingModerationController::class, 'history']);
    Route::post('/listings/{id}/approve', [ListingModerationController::class, 'approve']);
    Route::post('/listings/{id}/reject', [ListingModerationController::class, 'reject']);
    Route::post('/listings/{id}/remove', [ListingModerationController::class, 'remove']);
});
