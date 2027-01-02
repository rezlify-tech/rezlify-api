<?php

use App\Http\Controllers\Api\Admin\LawyerReviewController;
use App\Http\Controllers\Api\Admin\ListingModerationController;
use App\Http\Controllers\Api\Admin\OverviewController;
use App\Http\Controllers\Api\Admin\OrderDisputeController;
use App\Http\Controllers\Api\Admin\ReportController as AdminReportController;
use App\Http\Controllers\Api\Admin\SettingsController;
use App\Http\Controllers\Api\Admin\StaffController;
use App\Http\Controllers\Api\Admin\StatsController;
use App\Http\Controllers\Api\Admin\TownController as AdminTownController;
use App\Http\Controllers\Api\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\ArtisanController;
use App\Http\Controllers\Api\ArtisanMatchController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\EmailVerificationController;
use App\Http\Controllers\Api\CallController;
use App\Http\Controllers\Api\Admin\ActivityController;
use App\Http\Controllers\Api\Admin\AdminAuthController;
use App\Http\Controllers\Api\Admin\AwardController;
use App\Http\Controllers\Api\Admin\VerificationReviewController;
use App\Http\Controllers\Api\Admin\BookingDisputeController;
use App\Http\Controllers\Api\Admin\BusinessReviewController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\BookingMoneyController;
use App\Http\Controllers\Api\BookingReviewController;
use App\Http\Controllers\Api\BusinessController;
use App\Http\Controllers\Api\BusinessEditController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\ListingController;
use App\Http\Controllers\Api\ListingSuggestionController;
use App\Http\Controllers\Api\PhotoSearchController;
use App\Http\Controllers\Api\MyListingController;
use App\Http\Controllers\Api\LawyerController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PortfolioController;
use App\Http\Controllers\Api\PostController;
use App\Http\Controllers\Api\PostReactionController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\RankingController;
use App\Http\Controllers\Api\ReceiptVerifyController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\SavedController;
use App\Http\Controllers\Api\SellerProfileController;
use App\Http\Controllers\Api\ShopController;
use App\Http\Controllers\Api\ShareImageController;
use App\Http\Controllers\Api\TownController;
use App\Http\Controllers\Api\SitemapController;
use App\Http\Controllers\Api\VerificationController;
use App\Http\Middleware\EnsureEmailIsVerified;
use App\Http\Middleware\EnsureFeedOn;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsureStaff;
use App\Http\Middleware\LogStaffAction;
use App\Http\Middleware\RequireAdminSession;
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
        Route::post('/two-step', [AuthController::class, 'twoStep']);
        Route::post('/two-step/resend', [AuthController::class, 'twoStepResend']);
        Route::post('/google', [AuthController::class, 'google']);
        Route::post('/forgot-password', [PasswordResetController::class, 'forgot']);
        Route::post('/reset-password', [PasswordResetController::class, 'reset']);
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/email/send', [EmailVerificationController::class, 'send']);
        Route::post('/email/verify', [EmailVerificationController::class, 'verify'])->middleware('throttle:20,10,post-email-verify');
    });
});

/* ------------------------- payment notifications ------------------------- */

// The payment provider calls this when money arrives. Checked by signature and a direct confirmation.
Route::post('/webhooks/paystack', [\App\Http\Controllers\Api\SitePaymentController::class, 'paystack'])->middleware('throttle:120,1,post-webhooks-paystack');
Route::post('/webhooks/payments/{name}', [OrderController::class, 'webhook'])->middleware('throttle:120,1,post-webhooks-payments-name');
Route::get('/users/{id}/reviews', [ReviewController::class, 'index'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:api');
Route::get('/users/{id}', [SellerProfileController::class, 'show'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:api');
Route::get('/shops/{slug}', [ShopController::class, 'show'])->where('slug', '[a-z0-9-]{1,120}')->middleware('throttle:api');
Route::get('/sitemap', SitemapController::class)->middleware('throttle:30,1,get-sitemap');
Route::get('/listings/{id}/share.jpg', ShareImageController::class)->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:120,1,get-listings-id-share-jpg');

/* --------------------------------- public --------------------------------- */

Route::middleware('throttle:api')->group(function () {
    Route::get('/catalog/categories', [CatalogController::class, 'categories']);
    Route::get('/catalog/locations', [CatalogController::class, 'locations']);
    Route::get('/catalog/trades', [CatalogController::class, 'trades']);
    Route::get('/artisans', [ArtisanController::class, 'index']);
    Route::post('/artisans/match', ArtisanMatchController::class)->middleware('throttle:12,1,post-artisans-match');
    Route::get('/rankings', [RankingController::class, 'index']);
    Route::get('/shops/{slug}/portfolio', [PortfolioController::class, 'forShop'])->where('slug', '[a-z0-9-]{1,120}');
    Route::get('/shops/{slug}/packages', [\App\Http\Controllers\Api\PackageController::class, 'forShop'])->where('slug', '[a-z0-9-]{1,120}');
    Route::get('/lawyers', [LawyerController::class, 'index']);
    Route::post('/cart/quote', [\App\Http\Controllers\Api\CartController::class, 'quote'])->middleware('throttle:60,1,post-cart-quote');
    // "Talk to our experts": a custom website built and hosted by our team
    Route::get('/site-requests/options', [\App\Http\Controllers\Api\SiteRequestController::class, 'options']);
    Route::post('/site-requests', [\App\Http\Controllers\Api\SiteRequestController::class, 'store'])->middleware('throttle:5,60,post-site-requests');
    Route::post('/hosted-reports', [\App\Http\Controllers\Api\HostedReportController::class, 'store'])->middleware('throttle:5,60,post-hosted-reports');
    // A business website, as published.
    Route::get('/site-templates', [\App\Http\Controllers\Api\SiteTemplateController::class, 'index']);
    Route::get('/site-templates/{key}/preview', [\App\Http\Controllers\Api\SiteTemplateController::class, 'preview'])->where('key', '[a-z0-9-]{2,40}');
    Route::get('/sites/{name}', [\App\Http\Controllers\Api\PublicSiteController::class, 'show'])->where('name', '[a-z0-9-]{3,30}');
    Route::get('/audio-download', [\App\Http\Controllers\Api\SiteAudioPublicController::class, 'download'])->middleware('throttle:60,1,get-audio-download');
    Route::get('/public/audio/{token}', [\App\Http\Controllers\Api\SiteAudioShareController::class, 'show'])->where('token', '[a-z0-9]{10}')->middleware('throttle:120,1,get-public-audio');
    Route::get('/public/audio/{token}/download', [\App\Http\Controllers\Api\SiteAudioShareController::class, 'download'])->where('token', '[a-z0-9]{10}')->middleware('throttle:60,1,get-public-audio-download');
    Route::get('/previews/{token}', [\App\Http\Controllers\Api\SitePreviewController::class, 'show'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:120,1,get-previews-token');
    // Its shop window and basket (no account needed).
    Route::get('/sites/{name}/albums', [\App\Http\Controllers\Api\SiteAlbumController::class, 'index'])->where('name', '[a-z0-9-]{3,30}')->middleware('throttle:120,1,get-site-albums');
    Route::get('/sites/{name}/products', [\App\Http\Controllers\Api\SiteStorefrontController::class, 'products'])->where('name', '[a-z0-9-]{3,30}');
    Route::get('/sites/{name}/products/{slug}', [\App\Http\Controllers\Api\SiteStorefrontController::class, 'product'])->where(['name' => '[a-z0-9-]{3,30}', 'slug' => '[a-z0-9-]{1,140}']);
    Route::get('/sites/{name}/basket', [\App\Http\Controllers\Api\SiteStorefrontController::class, 'basket'])->where('name', '[a-z0-9-]{3,30}');
    Route::post('/sites/{name}/basket/items', [\App\Http\Controllers\Api\SiteStorefrontController::class, 'addItem'])->where('name', '[a-z0-9-]{3,30}')->middleware('throttle:60,1,post-site-basket-items');
    Route::patch('/sites/{name}/basket/items/{id}', [\App\Http\Controllers\Api\SiteStorefrontController::class, 'setItem'])->where(['name' => '[a-z0-9-]{3,30}', 'id' => '[0-9]+'])->middleware('throttle:120,1,patch-site-basket-items');
    Route::delete('/sites/{name}/basket/items/{id}', [\App\Http\Controllers\Api\SiteStorefrontController::class, 'removeItem'])->where(['name' => '[a-z0-9-]{3,30}', 'id' => '[0-9]+'])->middleware('throttle:120,1,delete-site-basket-items');
    // A private client gallery, opened by its link.
    Route::get('/galleries/{token}', [\App\Http\Controllers\Api\SiteGalleryController::class, 'view'])->where('token', '[a-z0-9]{24}')->middleware('throttle:120,1,get-galleries');
    Route::post('/galleries/{token}/unlock', [\App\Http\Controllers\Api\SiteGalleryController::class, 'unlock'])->where('token', '[a-z0-9]{24}')->middleware('throttle:10,1,post-gallery-unlock');
    Route::get('/galleries/{token}/download-all', [\App\Http\Controllers\Api\SiteGalleryController::class, 'downloadAll'])->where('token', '[a-z0-9]{24}')->middleware('throttle:6,1,get-gallery-zip');
    Route::put('/galleries/{token}/photos/{photo}/favourite', [\App\Http\Controllers\Api\SiteGalleryController::class, 'favourite'])->where(['token' => '[a-z0-9]{24}', 'photo' => '[0-9]+'])->middleware('throttle:120,1,put-gallery-favourite');
    Route::get('/galleries/{token}/photos/{photo}/download', [\App\Http\Controllers\Api\SiteGalleryController::class, 'download'])->where(['token' => '[a-z0-9]{24}', 'photo' => '[0-9]+'])->middleware('throttle:60,1,get-gallery-download');
    // A visitor fills a form on a website made with Rezlify AI.
    Route::post('/site-forms/{name}', [\App\Http\Controllers\Api\RezaiEnquiryController::class, 'store'])->where('name', '[a-z0-9-]{3,30}')->middleware('throttle:10,1,post-site-forms');
    Route::post('/site-forms-preview', [\App\Http\Controllers\Api\RezaiEnquiryController::class, 'preview'])->middleware('throttle:30,1,post-site-forms-preview');
    Route::post('/sites/{name}/enquiries', [\App\Http\Controllers\Api\SiteEnquiryController::class, 'store'])->where('name', '[a-z0-9-]{3,30}')->middleware('throttle:10,1,post-site-enquiries');
    Route::post('/sites/{name}/checkout', [\App\Http\Controllers\Api\SiteStorefrontController::class, 'checkout'])->where('name', '[a-z0-9-]{3,30}')->middleware('throttle:10,1,post-site-checkout');
    Route::get('/sites/{name}/orders/{code}', [\App\Http\Controllers\Api\SiteStorefrontController::class, 'order'])->where(['name' => '[a-z0-9-]{3,30}', 'code' => '[A-Za-z0-9]{6,8}'])->middleware('throttle:30,1,get-site-orders-code');
    // The feed: only while staff have it switched on (Settings → Feed).
    Route::middleware(EnsureFeedOn::class)->group(function () {
        Route::get('/feed', [PostController::class, 'feed']);
        Route::get('/shops/{slug}/posts', [PostController::class, 'forShop'])->where('slug', '[a-z0-9-]{1,120}');
        Route::get('/users/{id}/posts', [PostController::class, 'forUser'])->where('id', '[0-9A-Za-z]{26}');
        Route::get('/posts/{id}', [PostController::class, 'show'])->where('id', '[0-9A-Za-z]{26}');
        Route::get('/posts/{id}/comments', [PostReactionController::class, 'comments'])->where('id', '[0-9A-Za-z]{26}');
    });
    // Delivery files go from the browser straight to the API with a signed link (see BookingDeliveryController).
    Route::post('/delivery-uploads/{booking}/{user}', [\App\Http\Controllers\Api\BookingDeliveryController::class, 'upload'])
        ->where(['booking' => '[0-9A-Za-z]{26}', 'user' => '[0-9A-Za-z]{26}'])
        ->middleware(['signed:relative', 'throttle:60,10,post-delivery-uploads-booking-user'])
        ->name('delivery-upload');
    // Downloads too: a short-lived signed link, so big files don't pass through the website.
    Route::get('/delivery-files/{file}', [\App\Http\Controllers\Api\BookingDeliveryController::class, 'signedFile'])
        ->whereNumber('file')
        ->middleware(['signed:relative', 'throttle:120,10,get-delivery-files-file'])
        ->name('delivery-file');
    Route::get('/receipts/{code}', ReceiptVerifyController::class)->where('code', '[0-9A-Za-z-]{8,40}')->middleware('throttle:30,1,get-receipts-code');
    Route::get('/shops/{slug}/reviews', [BookingReviewController::class, 'shop'])->where('slug', '[a-z0-9-]{1,120}');
    Route::get('/rankings/leaders', [RankingController::class, 'leaders']);
    Route::get('/shops/{slug}/booking-form', [BookingController::class, 'form'])->where('slug', '[a-z0-9-]{1,120}');
    Route::get('/features', [CatalogController::class, 'features']);
    Route::post('/search/photo', PhotoSearchController::class)->middleware('throttle:6,1,post-search-photo');

    Route::get('/vehicles/lists', [\App\Http\Controllers\Api\VehicleController::class, 'lists']);
    Route::get('/property/fee', [\App\Http\Controllers\Api\PropertyController::class, 'fee']);
    Route::get('/sponsor/packages', [\App\Http\Controllers\Api\SponsorController::class, 'packages']);
    Route::get('/sponsored', [\App\Http\Controllers\Api\SponsorController::class, 'shown']);
    Route::get('/listings', [ListingController::class, 'index']);
    Route::get('/listings/shelves', [ListingController::class, 'shelves']);
    Route::get('/listings/feed', [ListingController::class, 'feed']);
    Route::get('/listings/{id}', [ListingController::class, 'show'])->where('id', '[0-9A-Za-z]{26}');
});

/* ------------------------------ forms and events --------------------------- */

// Anyone with the link. Many guests can share one network at a venue, so the limit is generous.
Route::get('/signup-cards', [\App\Http\Controllers\Api\PublicEventController::class, 'cards'])->middleware('throttle:600,1,get-signup-cards');
Route::get('/events/{slug}', [\App\Http\Controllers\Api\PublicEventController::class, 'show'])->where('slug', '[a-z0-9-]{3,90}')->middleware('throttle:event-view');
Route::post('/events/{slug}/line', [\App\Http\Controllers\Api\EventLineController::class, 'join'])->where('slug', '[a-z0-9-]{3,90}')->middleware('throttle:event-line');
Route::post('/events/{slug}/report', [\App\Http\Controllers\Api\EventReportController::class, 'store'])->where('slug', '[a-z0-9-]{3,90}')->middleware('throttle:120,1,post-events-report');
Route::post('/events/{slug}/register', [\App\Http\Controllers\Api\PublicEventController::class, 'register'])->where('slug', '[a-z0-9-]{3,90}')->middleware('throttle:event-book');
Route::post('/events/{slug}/tickets/{code}/refund', [\App\Http\Controllers\Api\EventRefundController::class, 'ask'])->where(['slug' => '[a-z0-9-]{3,90}', 'code' => '[A-Za-z0-9]{10}'])->middleware('throttle:60,1,post-events-refund');
Route::get('/events/{slug}/tickets/{code}', [\App\Http\Controllers\Api\PublicEventController::class, 'showTicket'])->where(['slug' => '[a-z0-9-]{3,90}', 'code' => '[A-Za-z0-9]{10}'])->middleware('throttle:event-ticket');

Route::post('/events/{slug}/flyer-made', [\App\Http\Controllers\Api\PublicEventController::class, 'flyerMade'])->where('slug', '[a-z0-9-]{3,90}')->middleware('throttle:120,1,post-events-flyer');

Route::post('/events/{slug}/orders/{reference}/check', [\App\Http\Controllers\Api\PublicEventController::class, 'checkOrder'])->where(['slug' => '[a-z0-9-]{3,90}', 'reference' => 'EV-[A-Z0-9]{12}'])->middleware('throttle:event-paid');

// The organiser.
// An unpublished Rezlify AI website, shown beside the chat. The long random token is the permission.
Route::get('/rezai-preview/{token}/{path}', [\App\Http\Controllers\Api\RezaiController::class, 'preview'])
    ->where(['token' => '[A-Za-z0-9]{40}', 'path' => '[A-Za-z0-9_\-/]{1,120}\.(html|css|js|svg|json|txt|jpg|png)'])->middleware('throttle:600,1,get-rezai-preview');

Route::middleware(['auth:sanctum', 'throttle:api'])->prefix('me/events')->group(function () {
    $events = \App\Http\Controllers\Api\EventController::class;
    Route::get('/', [$events, 'index']);
    Route::post('/', [$events, 'store'])->middleware(['throttle:20,60,post-me-events', \App\Http\Middleware\EnsureEmailIsVerified::class]);
    Route::get('/{id}', [$events, 'show'])->where('id', '[0-9A-Za-z]{26}');
    Route::patch('/{id}', [$events, 'update'])->where('id', '[0-9A-Za-z]{26}');
    Route::delete('/{id}', [$events, 'destroy'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/{id}/duplicate', [$events, 'duplicate'])->where('id', '[0-9A-Za-z]{26}')->middleware(['throttle:20,60,post-me-events-duplicate', \App\Http\Middleware\EnsureEmailIsVerified::class]);
    Route::post('/{id}/images', [$events, 'image'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:60,60,post-me-events-images');
    Route::post('/{id}/flyer', [$events, 'flyerArt'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:30,60,post-me-events-flyer');
    Route::delete('/{id}/flyer', [$events, 'removeFlyerArt'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/{id}/remove-mark', [\App\Http\Controllers\Api\FlyerMarkController::class, 'buy'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:20,60,post-me-events-remove-mark');
    Route::post('/{id}/remove-mark/check', [\App\Http\Controllers\Api\FlyerMarkController::class, 'check'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:120,60,post-me-events-remove-mark-check');
    Route::delete('/{id}/images/{kind}', [$events, 'removeImage'])->where(['id' => '[0-9A-Za-z]{26}', 'kind' => 'banner|logo']);
    Route::get('/{id}/registrations', [$events, 'registrations'])->where('id', '[0-9A-Za-z]{26}');
    Route::get('/{id}/registrations.csv', [$events, 'export'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/{id}/checkin', [$events, 'checkIn'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:300,1,post-me-events-checkin');
    $refunds = \App\Http\Controllers\Api\EventRefundController::class;
    $books = \App\Http\Controllers\Api\EventMoneyController::class;
    Route::get('/{id}/money', [$books, 'show'])->where('id', '[0-9A-Za-z]{26}');
    Route::get('/{id}/money.csv', [$books, 'download'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:30,60,get-me-events-money-csv');
    Route::get('/{id}/refunds', [$refunds, 'index'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/{id}/refunds/all', [$refunds, 'all'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:10,60,post-me-events-refund-all');
    Route::post('/{id}/refunds/{order}/approve', [$refunds, 'approve'])->where(['id' => '[0-9A-Za-z]{26}', 'order' => '[0-9]{1,18}']);
    Route::post('/{id}/refunds/{order}/decline', [$refunds, 'decline'])->where(['id' => '[0-9A-Za-z]{26}', 'order' => '[0-9]{1,18}']);
});

/* ------------------------------ signed in only ----------------------------- */

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::get('/listings/{id}/phone', [\App\Http\Controllers\Api\VehicleController::class, 'phone'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:30,10,get-listing-phone');
    Route::post('/listings', [ListingController::class, 'store'])->middleware(['throttle:post-ad', EnsureEmailIsVerified::class]);
    Route::post('/listings/suggest', ListingSuggestionController::class)->middleware('throttle:10,1,post-listings-suggest');
    Route::post('/listings/improve', [ListingSuggestionController::class, 'improve'])->middleware('throttle:10,1,post-listings-improve');

    // Business accounts: apply with shop photos; an admin approves.
    Route::get('/me/business', [BusinessController::class, 'show']);
    Route::post('/me/business', [BusinessController::class, 'apply'])->middleware(['throttle:5,10,post-me-business', EnsureEmailIsVerified::class]);
    Route::post('/me/business/renewal', [BusinessController::class, 'requestRenewal'])->middleware('throttle:5,60,post-me-business-renewal');
    Route::post('/me/business/services', [BusinessController::class, 'addServices'])->middleware('throttle:5,60,post-me-business-services');
    // Editing an approved business: small things straight away, bigger ones checked by staff.
    Route::patch('/me/business', [BusinessEditController::class, 'update']);
    Route::get('/me/lawyer', [LawyerController::class, 'mine']);
    Route::post('/me/lawyer', [LawyerController::class, 'store'])->middleware('throttle:10,60,post-me-lawyer');
    Route::post('/me/lawyer/payment', [LawyerController::class, 'requestPayment'])->middleware('throttle:5,60,post-me-lawyer-payment');
    // The website builder
    // "Bring your own code": websites people paste or upload.
    $hosted = \App\Http\Controllers\Api\HostedSiteController::class;
    Route::get('/me/hosted-sites', [$hosted, 'index']);
    Route::get('/me/hosted-sites/check', [$hosted, 'check'])->middleware('throttle:60,1,get-hosted-check');
    Route::post('/me/hosted-sites/uploads', [$hosted, 'startUpload'])->middleware(['throttle:60,60,post-hosted-upload', EnsureEmailIsVerified::class]);
    Route::put('/me/hosted-sites/uploads/{upload}/{index}', [$hosted, 'piece'])->where(['upload' => '[a-z0-9]{26}', 'index' => '[0-9]{1,3}'])->middleware('throttle:600,60,put-hosted-piece');
    Route::post('/me/hosted-sites', [$hosted, 'store'])->middleware(['throttle:30,60,post-hosted-publish', EnsureEmailIsVerified::class]);
    Route::get('/me/hosted-sites/{id}', [$hosted, 'show'])->where('id', '[0-9A-Za-z]{26}');
    Route::delete('/me/hosted-sites/{id}', [$hosted, 'destroy'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/me/hosted-sites/{id}/versions', [$hosted, 'update'])->where('id', '[0-9A-Za-z]{26}')->middleware(['throttle:30,60,post-hosted-publish', EnsureEmailIsVerified::class]);
    Route::post('/me/hosted-sites/{id}/versions/{number}/restore', [$hosted, 'restore'])->where(['id' => '[0-9A-Za-z]{26}', 'number' => '[0-9]{1,9}']);
    Route::post('/me/hosted-sites/{id}/take-down', [$hosted, 'takeDown'])->where('id', '[0-9A-Za-z]{26}');

    // Rezlify AI: describe a website, it is built in the background, then changed and published.
    $rezai = \App\Http\Controllers\Api\RezaiController::class;
    Route::get('/me/rezai', [$rezai, 'index']);
    Route::post('/me/rezai/pictures', [$rezai, 'picture'])->middleware(['throttle:60,60,post-me-rezai-pictures', EnsureEmailIsVerified::class]);
    Route::get('/me/rezai/photos', [$rezai, 'photos'])->middleware(['throttle:60,60,get-me-rezai-photos', EnsureEmailIsVerified::class]);
    Route::post('/me/rezai/photos', [$rezai, 'takePhoto'])->middleware(['throttle:60,60,post-me-rezai-photos', EnsureEmailIsVerified::class]);
    Route::get('/me/rezai/{id}/picture', [$rezai, 'sitePicture'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:120,60,get-me-rezai-picture');
    Route::get('/me/rezai/{id}/theme', [$rezai, 'theme'])->where('id', '[0-9A-Za-z]{26}');
    Route::get('/me/rezai/{id}/theme/looks', [$rezai, 'looks'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:200,60,get-me-rezai-looks');
    Route::post('/me/rezai/{id}/theme', [$rezai, 'retheme'])->where('id', '[0-9A-Za-z]{26}')->middleware(['throttle:200,60,post-me-rezai-theme', EnsureEmailIsVerified::class]);
    Route::post('/me/rezai/{id}/design', [$rezai, 'design'])->where('id', '[0-9A-Za-z]{26}')->middleware(['throttle:300,60,post-me-rezai-design', EnsureEmailIsVerified::class]);
    Route::post('/me/rezai/import', [$rezai, 'import'])->middleware(['throttle:10,60,post-me-rezai-import', EnsureEmailIsVerified::class]);
    Route::post('/me/rezai/documents', [$rezai, 'document'])->middleware(['throttle:30,60,post-me-rezai-documents', EnsureEmailIsVerified::class]);
    Route::post('/me/rezai/top-ups', [\App\Http\Controllers\Api\AiTopUpController::class, 'rezai'])->middleware(['throttle:20,60,post-me-rezai-top-up', EnsureEmailIsVerified::class]);
    Route::post('/me/rezai/plan/cancel', [\App\Http\Controllers\Api\AiTopUpController::class, 'cancelPlan'])->middleware('throttle:20,60,post-me-rezai-plan-cancel');
    Route::post('/me/rezai/top-ups/{reference}/check', [\App\Http\Controllers\Api\AiTopUpController::class, 'check'])->where('reference', 'AI-[A-Z0-9]{12}')->middleware('throttle:60,60,post-me-rezai-top-up-check');
    Route::get('/me/rezai/profile', [\App\Http\Controllers\Api\RezaiProfileController::class, 'show']);
    Route::put('/me/rezai/profile', [\App\Http\Controllers\Api\RezaiProfileController::class, 'update'])->middleware('throttle:60,60,put-me-rezai-profile');
    Route::post('/me/rezai', [$rezai, 'store'])->middleware(['throttle:20,60,post-me-rezai', EnsureEmailIsVerified::class]);
    Route::get('/me/rezai/{id}', [$rezai, 'show'])->where('id', '[0-9A-Za-z]{26}')->withoutMiddleware('throttle:api')->middleware('throttle:120,1,get-me-rezai');
    Route::post('/me/rezai/{id}/changes', [$rezai, 'change'])->where('id', '[0-9A-Za-z]{26}')->middleware(['throttle:30,60,post-me-rezai-changes', EnsureEmailIsVerified::class]);
    Route::get('/me/rezai/{id}/code', [$rezai, 'code'])->where('id', '[0-9A-Za-z]{26}');
    Route::get('/me/rezai/{id}/sections', [$rezai, 'sections'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/me/rezai/{id}/sections', [$rezai, 'arrange'])->where('id', '[0-9A-Za-z]{26}')->middleware(['throttle:200,60,post-me-rezai-sections', EnsureEmailIsVerified::class]);
    Route::post('/me/rezai/{id}/undo', [$rezai, 'undo'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/me/rezai/{id}/build', [$rezai, 'build'])->where('id', '[0-9A-Za-z]{26}')->middleware(['throttle:30,60,post-me-rezai-build', EnsureEmailIsVerified::class]);
    Route::post('/me/rezai/{id}/edit', [$rezai, 'edit'])->where('id', '[0-9A-Za-z]{26}')->middleware(['throttle:200,60,post-me-rezai-edit', EnsureEmailIsVerified::class]);
    Route::post('/me/rezai/{id}/stop', [$rezai, 'stop'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/me/rezai/{id}/publish', [$rezai, 'publish'])->where('id', '[0-9A-Za-z]{26}')->middleware(['throttle:30,60,post-me-rezai-publish', EnsureEmailIsVerified::class]);
    $inbox = \App\Http\Controllers\Api\RezaiEnquiryController::class;
    Route::get('/me/rezai/{id}/inbox', [$inbox, 'index'])->where('id', '[0-9A-Za-z]{26}');
    Route::delete('/me/rezai/{id}/inbox/{entry}', [$inbox, 'destroy'])->where(['id' => '[0-9A-Za-z]{26}', 'entry' => '[0-9A-Za-z]{26}']);
    Route::delete('/me/rezai/{id}', [$rezai, 'destroy'])->where('id', '[0-9A-Za-z]{26}');
    Route::get('/me/sites', [\App\Http\Controllers\Api\SiteBuilderController::class, 'sites']);
    Route::delete('/me/sites/{id}', [\App\Http\Controllers\Api\SiteBuilderController::class, 'destroySite'])->where('id', '[0-9A-Za-z]{26}');
    Route::get('/me/site', [\App\Http\Controllers\Api\SiteBuilderController::class, 'show'])->middleware(\App\Http\Middleware\RecordSiteHistory::class.':read');
    Route::post('/me/site', [\App\Http\Controllers\Api\SiteBuilderController::class, 'store'])->middleware('throttle:10,60,post-me-site');
    Route::patch('/me/site', [\App\Http\Controllers\Api\SiteBuilderController::class, 'update'])->middleware('throttle:120,60,patch-me-site')->middleware(\App\Http\Middleware\RecordSiteHistory::class);
    Route::put('/me/site/social', [\App\Http\Controllers\Api\SiteBuilderController::class, 'social'])->middleware('throttle:60,60,put-me-site-social')->middleware(\App\Http\Middleware\RecordSiteHistory::class);
    Route::post('/me/site/template', [\App\Http\Controllers\Api\SiteBuilderController::class, 'changeTemplate'])->middleware('throttle:20,60,post-me-site-template')->middleware(\App\Http\Middleware\RecordSiteHistory::class);
    Route::post('/me/site/template/undo', [\App\Http\Controllers\Api\SiteBuilderController::class, 'undoTemplate'])->middleware('throttle:20,60,post-me-site-template-undo')->middleware(\App\Http\Middleware\RecordSiteHistory::class);
    Route::post('/me/site/undo', [\App\Http\Controllers\Api\SiteHistoryController::class, 'undo'])->middleware([\App\Http\Middleware\RecordSiteHistory::class.':move', 'throttle:120,60,post-me-site-undo']);
    Route::post('/me/site/redo', [\App\Http\Controllers\Api\SiteHistoryController::class, 'redo'])->middleware([\App\Http\Middleware\RecordSiteHistory::class.':move', 'throttle:120,60,post-me-site-redo']);
    Route::post('/me/site/ai-fill', [\App\Http\Controllers\Api\SiteAiController::class, 'fill'])->middleware('throttle:6,1,post-me-site-ai-fill')->middleware(\App\Http\Middleware\RecordSiteHistory::class);
    Route::post('/me/site/ai-build', [\App\Http\Controllers\Api\SiteBuildAiController::class, 'build'])->middleware('throttle:6,1,post-me-site-ai-build');
    Route::post('/me/site/ai-finish', [\App\Http\Controllers\Api\SiteBuildAiController::class, 'finish'])->middleware('throttle:20,1,post-me-site-ai-finish');
    Route::post('/me/site/publish', [\App\Http\Controllers\Api\SiteBuilderController::class, 'publish'])->middleware('throttle:30,60,post-me-site-publish');
    Route::get('/me/site/preview-link', [\App\Http\Controllers\Api\SitePreviewController::class, 'current']);
    Route::post('/me/site/preview-link', [\App\Http\Controllers\Api\SitePreviewController::class, 'store'])->middleware('throttle:30,60,post-me-site-preview-link');
    Route::delete('/me/site/preview-link', [\App\Http\Controllers\Api\SitePreviewController::class, 'destroy']);
    Route::get('/me/site/galleries', [\App\Http\Controllers\Api\SiteGalleryController::class, 'index']);
    Route::post('/me/site/galleries', [\App\Http\Controllers\Api\SiteGalleryController::class, 'store'])->middleware('throttle:30,60,post-me-site-galleries');
    Route::get('/me/site/galleries/{id}', [\App\Http\Controllers\Api\SiteGalleryController::class, 'show'])->where('id', '[0-9]+');
    Route::patch('/me/site/galleries/{id}', [\App\Http\Controllers\Api\SiteGalleryController::class, 'update'])->where('id', '[0-9]+')->middleware('throttle:120,60,patch-me-site-galleries');
    Route::delete('/me/site/galleries/{id}', [\App\Http\Controllers\Api\SiteGalleryController::class, 'destroy'])->where('id', '[0-9]+');
    Route::post('/me/site/galleries/{id}/photos', [\App\Http\Controllers\Api\SiteGalleryController::class, 'upload'])->where('id', '[0-9]+')->middleware('throttle:300,60,post-me-site-gallery-photos');
    Route::delete('/me/site/galleries/{id}/photos/{photo}', [\App\Http\Controllers\Api\SiteGalleryController::class, 'destroyPhoto'])->where(['id' => '[0-9]+', 'photo' => '[0-9]+']);
    Route::get('/me/site/gallery-packs', [\App\Http\Controllers\Api\SiteGalleryPackController::class, 'index']);
    Route::post('/me/site/galleries/{id}/packs', [\App\Http\Controllers\Api\SiteGalleryPackController::class, 'buy'])->where('id', '[0-9]+')->middleware('throttle:20,60,post-me-site-gallery-packs');
    Route::post('/me/site/gallery-packs/{reference}/check', [\App\Http\Controllers\Api\SiteGalleryPackController::class, 'check'])->where('reference', 'GP-[A-Z0-9]{12}')->middleware('throttle:60,60,post-me-site-gallery-pack-check');
    Route::post('/me/ai-top-ups', [\App\Http\Controllers\Api\AiTopUpController::class, 'buy'])->middleware('throttle:20,60,post-me-ai-top-up');
    Route::post('/me/ai-top-ups/{reference}/check', [\App\Http\Controllers\Api\AiTopUpController::class, 'check'])->where('reference', 'AI-[A-Z0-9]{12}')->middleware('throttle:60,60,post-me-ai-top-up-check');
    Route::get('/me/site/audios', [\App\Http\Controllers\Api\SiteAudioController::class, 'index']);
    Route::post('/me/site/audios/uploads', [\App\Http\Controllers\Api\SiteAudioController::class, 'start'])->middleware('throttle:30,60,post-me-site-audio-start');
    Route::put('/me/site/audios/uploads/{upload}/{index}', [\App\Http\Controllers\Api\SiteAudioController::class, 'chunk'])->where(['upload' => '[a-z0-9]{26}', 'index' => '[0-9]+'])->middleware('throttle:1500,60,put-me-site-audio-chunk');
    Route::post('/me/site/audios/uploads/{upload}/complete', [\App\Http\Controllers\Api\SiteAudioController::class, 'complete'])->where('upload', '[a-z0-9]{26}')->middleware('throttle:30,60,post-me-site-audio-complete');
    Route::get('/me/site/audios/{id}', [\App\Http\Controllers\Api\SiteAudioController::class, 'show'])->where('id', '[0-9]+');
    Route::get('/me/site/audios/{id}/download', [\App\Http\Controllers\Api\SiteAudioController::class, 'download'])->where('id', '[0-9]+')->middleware('throttle:60,60,get-me-site-audio-download');
    Route::patch('/me/site/audios/{id}', [\App\Http\Controllers\Api\SiteAudioController::class, 'update'])->where('id', '[0-9]+')->middleware('throttle:120,60,patch-me-site-audios');
    Route::put('/me/site/audios/{id}/share', [\App\Http\Controllers\Api\SiteAudioController::class, 'share'])->where('id', '[0-9]+')->middleware('throttle:60,60,put-me-site-audios-share');
    Route::delete('/me/site/audios/{id}', [\App\Http\Controllers\Api\SiteAudioController::class, 'destroy'])->where('id', '[0-9]+');
    Route::get('/me/books', [\App\Http\Controllers\Api\SermonBookController::class, 'index']);
    Route::post('/me/books', [\App\Http\Controllers\Api\SermonBookController::class, 'store'])->middleware('throttle:30,60,post-me-books');
    Route::get('/me/books/{id}', [\App\Http\Controllers\Api\SermonBookController::class, 'show'])->where('id', '[0-9]+');
    Route::patch('/me/books/{id}', [\App\Http\Controllers\Api\SermonBookController::class, 'update'])->where('id', '[0-9]+')->middleware('throttle:600,60,patch-me-books');
    Route::delete('/me/books/{id}', [\App\Http\Controllers\Api\SermonBookController::class, 'destroy'])->where('id', '[0-9]+');
    Route::put('/me/books/{id}/images/{slot}', [\App\Http\Controllers\Api\SermonBookController::class, 'putImage'])->where(['id' => '[0-9]+', 'slot' => '[a-z]+'])->middleware('throttle:120,60,put-me-book-image');
    Route::get('/me/books/{id}/images/{slot}', [\App\Http\Controllers\Api\SermonBookController::class, 'getImage'])->where(['id' => '[0-9]+', 'slot' => '[a-z]+']);
    Route::get('/me/books/{id}/pdf', [\App\Http\Controllers\Api\SermonBookController::class, 'pdf'])->where('id', '[0-9]+')->middleware('throttle:10,60,get-me-book-pdf');
    Route::post('/me/books/{id}/publish', [\App\Http\Controllers\Api\SermonBookPaymentController::class, 'buy'])->where('id', '[0-9]+')->middleware('throttle:20,60,post-me-book-publish');
    Route::post('/me/books/{id}/tidy', [\App\Http\Controllers\Api\SermonBookTidyController::class, 'start'])->where('id', '[0-9]+')->middleware('throttle:20,60,post-me-book-tidy');
    Route::get('/me/books/{id}/tidy', [\App\Http\Controllers\Api\SermonBookTidyController::class, 'show'])->where('id', '[0-9]+')->middleware('throttle:120,60,get-me-book-tidy');
    Route::post('/me/books/{id}/tidy/accept', [\App\Http\Controllers\Api\SermonBookTidyController::class, 'accept'])->where('id', '[0-9]+')->middleware('throttle:60,60,post-me-book-tidy-accept');
    Route::post('/me/books/{id}/tidy/discard', [\App\Http\Controllers\Api\SermonBookTidyController::class, 'discard'])->where('id', '[0-9]+')->middleware('throttle:60,60,post-me-book-tidy-discard');
    Route::post('/me/books/{id}/write/plan', [\App\Http\Controllers\Api\SermonBookWriteController::class, 'plan'])->where('id', '[0-9]+')->middleware('throttle:20,60,post-me-book-write-plan');
    Route::get('/me/books/{id}/write', [\App\Http\Controllers\Api\SermonBookWriteController::class, 'outline'])->where('id', '[0-9]+')->middleware('throttle:120,60,get-me-book-write');
    Route::post('/me/books/{id}/write/start', [\App\Http\Controllers\Api\SermonBookWriteController::class, 'start'])->where('id', '[0-9]+')->middleware('throttle:20,60,post-me-book-write-start');
    Route::post('/me/books/{id}/write/retry', [\App\Http\Controllers\Api\SermonBookWriteController::class, 'retry'])->where('id', '[0-9]+')->middleware('throttle:20,60,post-me-book-write-retry');
    Route::post('/me/books/verses', [\App\Http\Controllers\Api\BookVersesController::class, 'fill'])->middleware('throttle:60,60,post-me-book-verses');
    Route::post('/me/books/chapter-ai', [\App\Http\Controllers\Api\BookChapterAiController::class, 'run'])->middleware('throttle:30,60,post-me-book-chapter-ai');
    Route::post('/me/books/arrange', [\App\Http\Controllers\Api\BookArrangeController::class, 'arrange'])->middleware('throttle:20,60,post-me-book-arrange');
    Route::get('/me/books/{id}/reviews', [\App\Http\Controllers\Api\SermonBookReviewController::class, 'mine'])->where('id', '[0-9]+')->middleware('throttle:120,60,get-me-book-reviews');
    Route::put('/me/books/{id}/reviews/{review}', [\App\Http\Controllers\Api\SermonBookReviewController::class, 'hide'])->where(['id' => '[0-9]+', 'review' => '[0-9]+'])->middleware('throttle:60,60,put-me-book-review');
    Route::post('/me/books/ai', [\App\Http\Controllers\Api\BookIdeaController::class, 'store'])->middleware('throttle:20,60,post-me-book-ai');
    Route::post('/me/books/{id}/ai/replan', [\App\Http\Controllers\Api\BookIdeaController::class, 'replan'])->middleware('throttle:20,60,post-me-book-ai-replan');
    Route::post('/me/videos/script', [\App\Http\Controllers\Api\VideoMakerController::class, 'script'])->middleware('throttle:30,60,post-me-video-script');
    Route::get('/me/videos/photos', [\App\Http\Controllers\Api\VideoMakerController::class, 'photos'])->middleware('throttle:120,1,get-me-video-photos');
    Route::post('/me/videos/photos/track', [\App\Http\Controllers\Api\VideoMakerController::class, 'trackPhoto'])->middleware('throttle:60,1,post-me-video-photo-track');
    Route::get('/me/videos/clips', [\App\Http\Controllers\Api\VideoMakerController::class, 'clips'])->middleware('throttle:120,1,get-me-video-clips');
    Route::post('/me/books/from-audio', [\App\Http\Controllers\Api\SermonBookTranscribeController::class, 'fromAudio'])->middleware('throttle:10,60,post-me-book-from-audio');
    Route::post('/me/books/{id}/transcript/retry', [\App\Http\Controllers\Api\SermonBookTranscribeController::class, 'retry'])->where('id', '[0-9]+')->middleware('throttle:20,60,post-me-book-transcript-retry');
    Route::put('/me/books/{id}/sale', [\App\Http\Controllers\Api\SermonBookSaleController::class, 'price'])->where('id', '[0-9]+')->middleware('throttle:60,60,put-me-book-sale');
    Route::get('/me/books/{id}/sale', [\App\Http\Controllers\Api\SermonBookSaleController::class, 'show'])->where('id', '[0-9]+');
    Route::get('/me/books/{id}/codes', [\App\Http\Controllers\Api\BookDiscountController::class, 'index'])->where('id', '[0-9]+');
    Route::post('/me/books/{id}/codes', [\App\Http\Controllers\Api\BookDiscountController::class, 'store'])->where('id', '[0-9]+')->middleware('throttle:30,60,post-me-book-codes');
    Route::delete('/me/books/{id}/codes/{codeId}', [\App\Http\Controllers\Api\BookDiscountController::class, 'destroy'])->where(['id' => '[0-9]+', 'codeId' => '[0-9]+']);
    Route::patch('/me/books/{id}/codes/{codeId}', [\App\Http\Controllers\Api\BookDiscountController::class, 'site'])->where(['id' => '[0-9]+', 'codeId' => '[0-9]+']);
    Route::put('/me/books/{id}/share', [\App\Http\Controllers\Api\SermonBookShareController::class, 'update'])->where('id', '[0-9]+')->middleware('throttle:60,60,put-me-book-share');
    Route::post('/me/books/payments/{reference}/check', [\App\Http\Controllers\Api\SermonBookPaymentController::class, 'check'])->where('reference', 'BK-[A-Z0-9]{12}')->middleware('throttle:60,60,post-me-book-payment-check');
    Route::get('/me/site/publishing', [\App\Http\Controllers\Api\SitePublishingController::class, 'index']);
    Route::post('/me/site/publish-payments', [\App\Http\Controllers\Api\SitePublishingController::class, 'pay'])->middleware('throttle:20,60,post-me-site-publish-payments');
    Route::post('/me/site/publish-payments/{reference}/check', [\App\Http\Controllers\Api\SitePublishingController::class, 'check'])->where('reference', 'PB-[A-Z0-9]{12}')->middleware('throttle:60,60,post-me-site-publish-payment-check');
    Route::post('/me/site/photos', [\App\Http\Controllers\Api\SiteBuilderController::class, 'photo'])->middleware('throttle:60,60,post-me-site-photos');
    Route::post('/me/site/files', [\App\Http\Controllers\Api\SiteFileController::class, 'store'])->middleware('throttle:30,60,post-me-site-files');
    Route::get('/me/site/stock-photos', [\App\Http\Controllers\Api\SiteStockPhotoController::class, 'search'])->middleware('throttle:120,1,get-me-site-stock-photos');
    Route::post('/me/site/stock-photos/use', [\App\Http\Controllers\Api\SiteStockPhotoController::class, 'use'])->middleware('throttle:60,60,post-me-site-stock-photos');
    Route::post('/me/site/pages', [\App\Http\Controllers\Api\SiteBuilderController::class, 'storePage'])->middleware('throttle:60,60,post-me-site-pages')->middleware(\App\Http\Middleware\RecordSiteHistory::class);
    Route::post('/me/site/pages/order', [\App\Http\Controllers\Api\SiteBuilderController::class, 'orderPages'])->middleware(\App\Http\Middleware\RecordSiteHistory::class);
    Route::patch('/me/site/pages/{id}', [\App\Http\Controllers\Api\SiteBuilderController::class, 'updatePage'])->whereNumber('id')->middleware('throttle:120,60,patch-me-site-pages-id')->middleware(\App\Http\Middleware\RecordSiteHistory::class);
    Route::delete('/me/site/pages/{id}', [\App\Http\Controllers\Api\SiteBuilderController::class, 'destroyPage'])->whereNumber('id')->middleware(\App\Http\Middleware\RecordSiteHistory::class);
    Route::post('/me/site/pages/{id}/sections', [\App\Http\Controllers\Api\SiteBuilderController::class, 'storeSection'])->whereNumber('id')->middleware('throttle:120,60,post-me-site-sections')->middleware(\App\Http\Middleware\RecordSiteHistory::class);
    Route::post('/me/site/pages/{id}/sections/order', [\App\Http\Controllers\Api\SiteBuilderController::class, 'orderSections'])->whereNumber('id')->middleware(\App\Http\Middleware\RecordSiteHistory::class);
    Route::patch('/me/site/sections/{id}', [\App\Http\Controllers\Api\SiteBuilderController::class, 'updateSection'])->whereNumber('id')->middleware('throttle:300,60,patch-me-site-sections-id')->middleware(\App\Http\Middleware\RecordSiteHistory::class);
    Route::post('/me/site/sections/{id}/unlink', [\App\Http\Controllers\Api\SiteBuilderController::class, 'unlinkSection'])->whereNumber('id')->middleware(\App\Http\Middleware\RecordSiteHistory::class);
    Route::delete('/me/site/sections/{id}', [\App\Http\Controllers\Api\SiteBuilderController::class, 'destroySection'])->whereNumber('id')->middleware(\App\Http\Middleware\RecordSiteHistory::class);
    Route::get('/me/site/store-products', [\App\Http\Controllers\Api\SiteProductController::class, 'storeSlice']);
    Route::get('/me/site/products', [\App\Http\Controllers\Api\SiteProductController::class, 'index']);
    Route::post('/me/site/products', [\App\Http\Controllers\Api\SiteProductController::class, 'store'])->middleware('throttle:120,60,post-me-site-products');
    Route::get('/me/site/products/mine', [\App\Http\Controllers\Api\SiteProductController::class, 'mine']);
    Route::put('/me/site/products/{id}/sizes', [\App\Http\Controllers\Api\SiteProductController::class, 'sizes'])->whereNumber('id')->middleware('throttle:120,60,put-me-site-products-sizes');
    Route::post('/me/site/products/add', [\App\Http\Controllers\Api\SiteProductController::class, 'add'])->middleware('throttle:60,60,post-me-site-products-add');
    Route::post('/me/site/products/{id}/remove', [\App\Http\Controllers\Api\SiteProductController::class, 'remove'])->whereNumber('id');
    Route::post('/me/site/products/bulk', [\App\Http\Controllers\Api\SiteProductController::class, 'bulk'])->middleware('throttle:60,60,post-me-site-products-bulk');
    Route::post('/me/site/products/order', [\App\Http\Controllers\Api\SiteProductController::class, 'order']);
    Route::patch('/me/site/products/{id}', [\App\Http\Controllers\Api\SiteProductController::class, 'update'])->whereNumber('id')->middleware('throttle:300,60,patch-me-site-products-id');
    Route::delete('/me/site/products/{id}', [\App\Http\Controllers\Api\SiteProductController::class, 'destroy'])->whereNumber('id');
    Route::put('/me/site/products/{id}/options', [\App\Http\Controllers\Api\SiteProductController::class, 'options'])->whereNumber('id')->middleware('throttle:60,60,put-me-site-products-options');
    Route::put('/me/site/products/{id}/choices', [\App\Http\Controllers\Api\SiteProductController::class, 'choices'])->whereNumber('id')->middleware('throttle:60,60,put-me-site-products-choices');
    Route::patch('/me/site/products/{id}/variants/{variantId}', [\App\Http\Controllers\Api\SiteProductController::class, 'variant'])->whereNumber(['id', 'variantId'])->middleware('throttle:600,60,patch-me-site-variants');
    Route::post('/me/site/products/{id}/photos', [\App\Http\Controllers\Api\SiteProductController::class, 'addPhotos'])->whereNumber('id')->middleware('throttle:60,60,post-me-site-products-photos');
    Route::patch('/me/site/products/{id}/photos', [\App\Http\Controllers\Api\SiteProductController::class, 'keepPhotos'])->whereNumber('id');

    // Studio's Products page: the whole account's list.
    Route::get('/me/products', [\App\Http\Controllers\Api\LibraryProductController::class, 'index']);
    Route::post('/me/products', [\App\Http\Controllers\Api\LibraryProductController::class, 'store'])->middleware('throttle:120,60,post-me-products');
    Route::get('/me/products/{id}', [\App\Http\Controllers\Api\LibraryProductController::class, 'show'])->whereNumber('id');
    Route::patch('/me/products/{id}', [\App\Http\Controllers\Api\LibraryProductController::class, 'update'])->whereNumber('id')->middleware('throttle:300,60,patch-me-products-id');
    Route::delete('/me/products/{id}', [\App\Http\Controllers\Api\LibraryProductController::class, 'destroy'])->whereNumber('id');
    Route::put('/me/products/{id}/sizes', [\App\Http\Controllers\Api\LibraryProductController::class, 'sizes'])->whereNumber('id')->middleware('throttle:120,60,put-me-products-sizes');
    Route::put('/me/products/{id}/choices', [\App\Http\Controllers\Api\LibraryProductController::class, 'choices'])->whereNumber('id')->middleware('throttle:60,60,put-me-products-choices');
    Route::post('/me/products/{id}/photos', [\App\Http\Controllers\Api\LibraryProductController::class, 'addPhotos'])->whereNumber('id')->middleware('throttle:60,60,post-me-products-photos');
    Route::patch('/me/products/{id}/photos', [\App\Http\Controllers\Api\LibraryProductController::class, 'keepPhotos'])->whereNumber('id');
    Route::get('/me/products/{id}/market', [\App\Http\Controllers\Api\ProductMarketController::class, 'show'])->whereNumber('id');
    Route::put('/me/products/{id}/market', [\App\Http\Controllers\Api\ProductMarketController::class, 'update'])->whereNumber('id')->middleware('throttle:post-ad');
    Route::delete('/me/products/{id}/market', [\App\Http\Controllers\Api\ProductMarketController::class, 'destroy'])->whereNumber('id');
    Route::get('/me/site/orders', [\App\Http\Controllers\Api\SiteOrderController::class, 'index']);
    Route::get('/me/site/enquiries', [\App\Http\Controllers\Api\SiteEnquiryController::class, 'index']);
    Route::patch('/me/site/enquiries/{id}', [\App\Http\Controllers\Api\SiteEnquiryController::class, 'update'])->where('id', '[0-9]{1,12}')->middleware('throttle:120,60,patch-me-site-enquiries-id');
    Route::get('/me/site/delivery', [\App\Http\Controllers\Api\SiteOrderController::class, 'delivery']);
    Route::put('/me/site/delivery', [\App\Http\Controllers\Api\SiteOrderController::class, 'updateDelivery'])->middleware('throttle:30,60,put-me-site-delivery');
    Route::get('/me/site/card-fee', [\App\Http\Controllers\Api\SiteCardFeeController::class, 'show']);
    Route::put('/me/site/card-fee', [\App\Http\Controllers\Api\SiteCardFeeController::class, 'update'])->middleware('throttle:30,60,put-me-site-card-fee');
    Route::get('/me/site/kitchen', [\App\Http\Controllers\Api\SiteOrderController::class, 'kitchen']);
    Route::put('/me/site/kitchen', [\App\Http\Controllers\Api\SiteOrderController::class, 'updateKitchen'])->middleware('throttle:30,60,put-me-site-kitchen');
    Route::post('/me/site/kitchen/pause', [\App\Http\Controllers\Api\SiteOrderController::class, 'pauseKitchen'])->middleware('throttle:60,60,post-me-site-kitchen-pause');
    Route::get('/me/site/earnings', [\App\Http\Controllers\Api\SiteOrderController::class, 'earnings']);
    Route::get('/me/earnings', [\App\Http\Controllers\Api\EarningsController::class, 'show']);
    Route::get('/me/site/orders/{id}', [\App\Http\Controllers\Api\SiteOrderController::class, 'show'])->where('id', '[0-9A-Za-z]{26}');
    Route::patch('/me/site/orders/{id}', [\App\Http\Controllers\Api\SiteOrderController::class, 'update'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:120,60,patch-me-site-orders-id');
    Route::get('/me/packages', [\App\Http\Controllers\Api\PackageController::class, 'mine']);
    Route::post('/me/packages', [\App\Http\Controllers\Api\PackageController::class, 'store'])->middleware('throttle:30,60,post-me-packages');
    Route::post('/me/packages/order', [\App\Http\Controllers\Api\PackageController::class, 'order']);
    Route::patch('/me/packages/{id}', [\App\Http\Controllers\Api\PackageController::class, 'update'])->whereNumber('id')->middleware('throttle:60,60,patch-me-packages-id');
    Route::delete('/me/packages/{id}', [\App\Http\Controllers\Api\PackageController::class, 'destroy'])->whereNumber('id');
    Route::post('/packages/{id}/buy', [\App\Http\Controllers\Api\PackageController::class, 'buy'])->whereNumber('id')->middleware(['throttle:10,60,post-packages-id-buy', \App\Http\Middleware\EnsureEmailIsVerified::class]);
    Route::get('/me/portfolio', [PortfolioController::class, 'mine']);
    Route::post('/me/portfolio', [PortfolioController::class, 'store'])->middleware('throttle:20,60,post-me-portfolio');
    Route::post('/me/portfolio/order', [PortfolioController::class, 'order']);
    Route::post('/me/portfolio/{id}', [PortfolioController::class, 'update'])->whereNumber('id')->middleware('throttle:60,60,post-me-portfolio-id');
    Route::delete('/me/portfolio/{id}', [PortfolioController::class, 'destroy'])->whereNumber('id');
    Route::post('/me/business/photos', [BusinessEditController::class, 'addPhotos'])->middleware('throttle:20,60,post-me-business-photos');
    Route::delete('/me/business/photos/{photo}', [BusinessEditController::class, 'removePhoto'])->whereNumber('photo');
    Route::post('/me/business/photos/{photo}/cover', [BusinessEditController::class, 'setCover'])->whereNumber('photo');
    Route::post('/me/business/changes', [BusinessEditController::class, 'requestChanges'])->middleware('throttle:10,60,post-me-business-changes');
    Route::delete('/me/business/changes', [BusinessEditController::class, 'withdrawChanges']);

    // Booking an artisan.
    Route::post('/shops/{slug}/bookings', [BookingController::class, 'store'])->where('slug', '[a-z0-9-]{1,120}')->middleware(['throttle:10,60,post-shops-slug-bookings', EnsureEmailIsVerified::class]);
    Route::get('/me/bookings', [BookingController::class, 'mine']);
    Route::get('/me/business/bookings', [BookingController::class, 'incoming']);
    Route::get('/bookings/{id}', [BookingController::class, 'show'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/bookings/{id}/accept', [BookingController::class, 'accept'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/bookings/{id}/discuss', [BookingController::class, 'discuss'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:30,60,post-bookings-id-discuss');
    Route::post('/bookings/{id}/decline', [BookingController::class, 'decline'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/bookings/{id}/cancel', [BookingController::class, 'cancel'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/bookings/{id}/invoice', [BookingMoneyController::class, 'invoice'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/bookings/{id}/pay', [BookingMoneyController::class, 'pay'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/bookings/{id}/simulate-payment', [BookingMoneyController::class, 'simulatePayment'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/bookings/{id}/done', [BookingMoneyController::class, 'done'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/bookings/{id}/confirm', [BookingMoneyController::class, 'confirm'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/bookings/{id}/dispute', [BookingMoneyController::class, 'dispute'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/bookings/{id}/refund', [BookingMoneyController::class, 'refund'])->where('id', '[0-9A-Za-z]{26}');
    Route::get('/bookings/{id}/receipt', [BookingMoneyController::class, 'receipt'])->where('id', '[0-9A-Za-z]{26}');
    Route::get('/bookings/{id}/contract', [BookingMoneyController::class, 'contract'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/bookings/{id}/deliveries', [\App\Http\Controllers\Api\BookingDeliveryController::class, 'store'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:20,60,post-bookings-id-deliveries');
    Route::post('/bookings/{id}/changes', [\App\Http\Controllers\Api\BookingDeliveryController::class, 'changes'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:20,60,post-bookings-id-changes');
    Route::get('/bookings/{id}/deliveries/{delivery}/files/{file}', [\App\Http\Controllers\Api\BookingDeliveryController::class, 'file'])->where('id', '[0-9A-Za-z]{26}')->whereNumber(['delivery', 'file']);
    Route::post('/bookings/{id}/upload-url', [\App\Http\Controllers\Api\BookingDeliveryController::class, 'uploadUrl'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:30,60,post-bookings-id-upload-url');
    Route::delete('/bookings/{id}/uploads/{file}', [\App\Http\Controllers\Api\BookingDeliveryController::class, 'removeUpload'])->where('id', '[0-9A-Za-z]{26}')->whereNumber('file');
    Route::post('/bookings/{id}/review', [BookingReviewController::class, 'store'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:20,1,post-bookings-id-review');

    Route::get('/me/listings', [MyListingController::class, 'index']);
    Route::patch('/me/listings/{id}', [MyListingController::class, 'update']);
    Route::get('/me/listings/{id}', [MyListingController::class, 'show']);
    Route::post('/me/listings/{id}', [MyListingController::class, 'edit'])->middleware('throttle:post-ad');
    Route::delete('/me/listings/{id}', [MyListingController::class, 'destroy']);
    Route::post('/me/listings/{id}/sponsor', [\App\Http\Controllers\Api\SponsorController::class, 'pay'])->middleware('throttle:20,60,post-sponsor');
    Route::post('/me/sponsor/{reference}/check', [\App\Http\Controllers\Api\SponsorController::class, 'check'])->where('reference', 'SP-[A-Z0-9]{12}')->middleware('throttle:120,60,post-sponsor-check');
    Route::post('/me/listings/{id}/fee', [\App\Http\Controllers\Api\PropertyController::class, 'pay'])->middleware('throttle:20,60,post-property-fee');
    Route::post('/me/listings/{id}/fee/check', [\App\Http\Controllers\Api\PropertyController::class, 'check'])->middleware('throttle:120,60,post-property-fee-check');
    Route::post('/me/listings/{id}/still-available', [\App\Http\Controllers\Api\PropertyController::class, 'stillAvailable'])->middleware('throttle:60,60,post-property-still');

    // Chat
    Route::get('/conversations', [ChatController::class, 'index']);
    Route::get('/conversations/unread-count', [ChatController::class, 'unreadCount']);
    Route::get('/conversations/{id}', [ChatController::class, 'show'])->whereNumber('id');
    Route::post('/conversations/{id}/read', [ChatController::class, 'read'])->whereNumber('id');
    Route::middleware('throttle:chat')->group(function () {
        Route::post('/conversations', [ChatController::class, 'start'])->middleware(EnsureEmailIsVerified::class);
        Route::post('/conversations/{id}/messages', [ChatController::class, 'send'])->whereNumber('id');
    });
    Route::delete('/conversations/{id}/messages/{messageId}', [ChatController::class, 'destroy'])->whereNumber(['id', 'messageId']);

    // Buy now (escrow)
    Route::post('/reports', [ReportController::class, 'store'])->middleware('throttle:reports');

    Route::patch('/me/profile', [AccountController::class, 'profile']);
    // "My town isn't listed": add a town (pending until staff check it).
    Route::post('/towns', [TownController::class, 'store'])->middleware('throttle:10,60,post-towns');
    Route::post('/me/avatar', [AccountController::class, 'uploadAvatar'])->middleware('throttle:20,60,post-me-avatar');
    Route::delete('/me/avatar', [AccountController::class, 'removeAvatar']);
    Route::post('/me/password', [AccountController::class, 'password'])->middleware('throttle:10,60,post-me-password');
    Route::patch('/me/notifications', [AccountController::class, 'notifications']);
    Route::delete('/me', [AccountController::class, 'destroy'])->middleware('throttle:5,60,delete-me');

    Route::get('/me/saved', [SavedController::class, 'index']);
    Route::get('/me/saved/ids', [SavedController::class, 'ids']);
    Route::post('/listings/{id}/save', [SavedController::class, 'store'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:60,1,post-listings-id-save');
    Route::delete('/listings/{id}/save', [SavedController::class, 'destroy'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:60,1,delete-listings-id-save');

    Route::post('/orders', [OrderController::class, 'store'])->middleware(['throttle:orders', EnsureEmailIsVerified::class]);
    // A store's cart: one payment for several products from one seller
    Route::post('/orders/cart', [\App\Http\Controllers\Api\CartController::class, 'store'])->middleware(['throttle:orders', EnsureEmailIsVerified::class]);
    Route::get('/me/orders', [OrderController::class, 'index']);
    Route::get('/orders/{id}', [OrderController::class, 'show'])->where('id', '[0-9A-Za-z]{26}');
    Route::middleware(EnsureFeedOn::class)->group(function () {
        Route::post('/posts', [PostController::class, 'store'])->middleware(['throttle:10,60,post-posts', EnsureEmailIsVerified::class]);
        Route::delete('/posts/{id}', [PostController::class, 'destroy'])->where('id', '[0-9A-Za-z]{26}');
        Route::post('/posts/{id}/like', [PostReactionController::class, 'like'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:60,1,post-posts-id-like');
        Route::delete('/posts/{id}/like', [PostReactionController::class, 'unlike'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:60,1,delete-posts-id-like');
        Route::post('/posts/{id}/comments', [PostReactionController::class, 'store'])->where('id', '[0-9A-Za-z]{26}')->middleware(['throttle:20,1,post-posts-id-comments', EnsureEmailIsVerified::class]);
        Route::delete('/comments/{id}', [PostReactionController::class, 'destroy'])->whereNumber('id');
    });
    Route::get('/orders/{id}/receipt', [OrderController::class, 'receipt'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/orders/{id}/cancel', [OrderController::class, 'cancel'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/orders/{id}/simulate-payment', [OrderController::class, 'simulatePayment'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/orders/{id}/handed-over', [OrderController::class, 'handedOver'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/orders/{id}/confirm', [OrderController::class, 'confirm'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/orders/{id}/release-code', [OrderController::class, 'releaseCode'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:10,1,post-orders-id-release-code');
    Route::post('/orders/{id}/dispute', [OrderController::class, 'dispute'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/orders/{id}/refund', [OrderController::class, 'refund'])->where('id', '[0-9A-Za-z]{26}');
    Route::post('/orders/{id}/review', [ReviewController::class, 'store'])->where('id', '[0-9A-Za-z]{26}')->middleware('throttle:20,1,post-orders-id-review');
    Route::post('/reviews/{id}/reply', [ReviewController::class, 'reply'])->whereNumber('id')->middleware('throttle:20,1,post-reviews-id-reply');

    // Seller verification (BVN/NIN + selfie, then a bank account in the same name)
    Route::get('/verification', [VerificationController::class, 'status']);
    Route::get('/verification/banks', [VerificationController::class, 'banks']);
    Route::post('/verification/identity', [VerificationController::class, 'identity'])->middleware('throttle:verify');
    Route::post('/verification/account/lookup', [VerificationController::class, 'lookup'])->middleware('throttle:verify-lookup');
    Route::post('/verification/account', [VerificationController::class, 'account'])->middleware('throttle:verify');
    Route::post('/verification/check', [\App\Http\Controllers\Api\PaystackIdentityController::class, 'store'])->middleware('throttle:verify');
    Route::get('/verification/check', [\App\Http\Controllers\Api\PaystackIdentityController::class, 'show']);

    // Video meetings (up to 4 people, 35 minutes, one start a day)
    Route::get('/meetings/today', [\App\Http\Controllers\Api\MeetingController::class, 'today']);
    Route::get('/meetings/recent', [\App\Http\Controllers\Api\MeetingController::class, 'recent']);
    Route::get('/meetings/upcoming', [\App\Http\Controllers\Api\MeetingController::class, 'upcoming']);
    Route::post('/meetings/plan', [\App\Http\Controllers\Api\MeetingController::class, 'plan'])->middleware('throttle:30,60,post-meetings-plan');
    Route::post('/meetings', [\App\Http\Controllers\Api\MeetingController::class, 'start'])->middleware('throttle:10,60,post-meetings');
    Route::get('/meetings/{code}', [\App\Http\Controllers\Api\MeetingController::class, 'show'])->where('code', '[A-Za-z0-9]{6,12}');
    Route::post('/meetings/{code}/join', [\App\Http\Controllers\Api\MeetingController::class, 'join'])->where('code', '[A-Za-z0-9]{6,12}')->middleware('throttle:30,10,post-meetings-code-join');
    Route::post('/meetings/{code}/leave', [\App\Http\Controllers\Api\MeetingController::class, 'leave'])->where('code', '[A-Za-z0-9]{6,12}');
    Route::post('/meetings/{code}/end', [\App\Http\Controllers\Api\MeetingController::class, 'end'])->where('code', '[A-Za-z0-9]{6,12}');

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

Route::post('/track', [\App\Http\Controllers\Api\PageViewController::class, 'store']);

// The unsubscribe link in promotional emails (signed, so it only works for its own recipient).
Route::match(['get', 'post'], '/unsubscribe/{user}', \App\Http\Controllers\Api\UnsubscribeController::class)
    ->name('mail.unsubscribe')->middleware(['signed', 'throttle:30,1,unsubscribe']);

/* --------------------------- moderators and admins --------------------------- */

// The admin app's sign-in: password, then a 6-digit code by email.
Route::prefix('admin-auth')->group(function () {
    Route::post('/login', [AdminAuthController::class, 'login'])->middleware('throttle:auth');
    Route::post('/verify', [AdminAuthController::class, 'verify'])->middleware('throttle:20,10,post-verify');
    Route::post('/resend', [AdminAuthController::class, 'resend'])->middleware('throttle:6,10,post-resend');
    Route::post('/logout', [AdminAuthController::class, 'logout'])->middleware('auth:sanctum');
});

Route::prefix('admin')->middleware(['auth:sanctum', EnsureStaff::class, RequireAdminSession::class, LogStaffAction::class, 'throttle:api'])->group(function () {
    // Each area needs a permission from the staff member's role (App\Support\StaffPermissions).
    $can = fn (string ...$permissions) => EnsurePermission::class.':'.implode(',', $permissions);

    Route::get('/overview', OverviewController::class);
    Route::get('/stats', StatsController::class);

    // Promotional emails.
    Route::middleware($can('mailing.send'))->prefix('mailing')->group(function () {
        $m = \App\Http\Controllers\Api\Admin\MailingController::class;
        Route::get('/meta', [$m, 'meta']);
        Route::get('/', [$m, 'index']);
        Route::post('/', [$m, 'store']);
        Route::post('/preview', [$m, 'preview'])->middleware('throttle:120,1,admin-mail-preview');
        Route::post('/image', [$m, 'image'])->middleware('throttle:60,10,admin-mail-image');
        Route::patch('/settings', [$m, 'settings']);
        Route::get('/{id}', [$m, 'show'])->whereNumber('id');
        Route::patch('/{id}', [$m, 'update'])->whereNumber('id');
        Route::delete('/{id}', [$m, 'destroy'])->whereNumber('id');
        Route::post('/{id}/test', [$m, 'test'])->whereNumber('id')->middleware('throttle:20,10,admin-mail-test');
        Route::post('/{id}/send', [$m, 'send'])->whereNumber('id');
        Route::post('/{id}/unschedule', [$m, 'unschedule'])->whereNumber('id');
        Route::post('/{id}/cancel', [$m, 'cancel'])->whereNumber('id');
        Route::post('/{id}/duplicate', [$m, 'duplicate'])->whereNumber('id');
    });
    Route::get('/analytics', \App\Http\Controllers\Api\Admin\AnalyticsController::class)->middleware($can('users.view', 'settings.manage'));
    Route::get('/analytics/visitors', [\App\Http\Controllers\Api\Admin\VisitorController::class, 'index'])->middleware($can('users.view'));
    Route::get('/analytics/visitors/{visitor}', [\App\Http\Controllers\Api\Admin\VisitorController::class, 'show'])->where('visitor', '[a-f0-9]{8,32}')->middleware($can('users.view'));

    Route::middleware($can('ads.review'))->group(function () {
        Route::get('/listings', [ListingModerationController::class, 'index']);
        Route::get('/listings/{id}/history', [ListingModerationController::class, 'history']);
        Route::post('/listings/{id}/approve', [ListingModerationController::class, 'approve']);
        Route::post('/listings/{id}/reject', [ListingModerationController::class, 'reject']);
        Route::post('/listings/{id}/remove', [ListingModerationController::class, 'remove']);
    });

    Route::middleware($can('orders.disputes'))->group(function () {
        Route::get('/orders', [OrderDisputeController::class, 'index']);
        Route::get('/orders/{id}', [OrderDisputeController::class, 'show'])->where('id', '[0-9A-Za-z]{26}');
        Route::post('/orders/{id}/resolve', [OrderDisputeController::class, 'resolve'])->where('id', '[0-9A-Za-z]{26}');
    });

    Route::middleware($can('users.view'))->group(function () {
        Route::get('/users', [AdminUserController::class, 'index']);
        Route::get('/users/{id}', [AdminUserController::class, 'show'])->where('id', '[0-9A-Za-z]{26}');
    });
    Route::middleware($can('users.suspend'))->group(function () {
        Route::post('/users/{id}/suspend', [AdminUserController::class, 'suspend'])->where('id', '[0-9A-Za-z]{26}');
        Route::post('/users/{id}/reinstate', [AdminUserController::class, 'reinstate'])->where('id', '[0-9A-Za-z]{26}');
    });

    // Events and forms: look, stop and bring back.
    Route::middleware($can('users.suspend'))->group(function () {
        Route::get('/events', [\App\Http\Controllers\Api\Admin\EventReviewController::class, 'index']);
        Route::post('/events/{id}/stop', [\App\Http\Controllers\Api\Admin\EventReviewController::class, 'stop'])->where('id', '[0-9A-Za-z]{26}');
        Route::post('/events/{id}/restore', [\App\Http\Controllers\Api\Admin\EventReviewController::class, 'restore'])->where('id', '[0-9A-Za-z]{26}');
    });

    Route::middleware($can('reports.handle'))->group(function () {
        Route::get('/reports', [AdminReportController::class, 'index']);
        Route::post('/reports/resolve', [AdminReportController::class, 'resolve']);
    });

    Route::middleware($can('businesses.review', 'money.confirm'))->get('/businesses', [BusinessReviewController::class, 'index']);
    Route::middleware($can('businesses.review'))->group(function () {
        Route::get('/businesses/{id}/cac-document', [BusinessReviewController::class, 'cacDocument'])->whereNumber('id');
        Route::post('/businesses/{id}/approve', [BusinessReviewController::class, 'approve'])->whereNumber('id');
        Route::post('/businesses/{id}/reject', [BusinessReviewController::class, 'reject'])->whereNumber('id');
        Route::post('/businesses/{id}/suspend', [BusinessReviewController::class, 'suspend'])->whereNumber('id');
        Route::post('/businesses/{id}/reinstate', [BusinessReviewController::class, 'reinstate'])->whereNumber('id');
        Route::post('/businesses/{id}/cac', [BusinessReviewController::class, 'cac'])->whereNumber('id');
        Route::post('/businesses/{id}/services/approve', [BusinessReviewController::class, 'approveServices'])->whereNumber('id');
        Route::post('/businesses/{id}/services/reject', [BusinessReviewController::class, 'rejectServices'])->whereNumber('id');
        Route::post('/businesses/{id}/changes/approve', [BusinessReviewController::class, 'approveChanges'])->whereNumber('id');
        Route::post('/businesses/{id}/changes/reject', [BusinessReviewController::class, 'rejectChanges'])->whereNumber('id');
    });
    Route::middleware($can('money.confirm'))->group(function () {
        Route::post('/businesses/{id}/renew', [BusinessReviewController::class, 'renew'])->whereNumber('id');
        Route::post('/businesses/{id}/renewal/decline', [BusinessReviewController::class, 'declineRenewal'])->whereNumber('id');
    });

    Route::middleware($can('businesses.review', 'money.confirm'))->get('/lawyers', [LawyerReviewController::class, 'index']);
    Route::middleware($can('businesses.review'))->group(function () {
        Route::get('/lawyers/{id}/certificate', [LawyerReviewController::class, 'certificate'])->whereNumber('id');
        Route::post('/lawyers/{id}/approve', [LawyerReviewController::class, 'approve'])->whereNumber('id');
        Route::post('/lawyers/{id}/reject', [LawyerReviewController::class, 'reject'])->whereNumber('id');
    });
    Route::middleware($can('money.confirm'))->group(function () {
        Route::post('/lawyers/{id}/payment/confirm', [LawyerReviewController::class, 'confirmPayment'])->whereNumber('id');
        Route::post('/lawyers/{id}/payment/decline', [LawyerReviewController::class, 'declinePayment'])->whereNumber('id');
    });

    // Paid website publishing: who has paid, whose time is ending, which websites are paused.
    Route::middleware($can('money.confirm'))->get('/website-publishing', [\App\Http\Controllers\Api\Admin\SitePublishingController::class, 'index']);
    Route::middleware($can('money.confirm'))->get('/book-payments', [\App\Http\Controllers\Api\Admin\BookPaymentsController::class, 'index']);
    Route::middleware($can('users.view'))->get('/books', [\App\Http\Controllers\Api\Admin\AdminBooksController::class, 'index']);
    Route::middleware($can('users.view'))->get('/books/{id}', [\App\Http\Controllers\Api\Admin\AdminBooksController::class, 'show'])->whereNumber('id');

    // Websites people brought themselves, and reports about them.
    Route::middleware($can('businesses.review'))->group(function () {
        $h = \App\Http\Controllers\Api\Admin\HostedSiteController::class;
        Route::get('/hosted-sites', [$h, 'index']);
        Route::post('/hosted-sites/{id}/remove', [$h, 'remove'])->where('id', '[0-9A-Za-z]{26}');
        Route::post('/hosted-sites/{id}/allow', [$h, 'allow'])->where('id', '[0-9A-Za-z]{26}');
        Route::post('/hosted-sites/{id}/dismiss', [$h, 'dismiss'])->where('id', '[0-9A-Za-z]{26}');
    });

    // Custom website requests ("Talk to our experts")
    Route::middleware($can('businesses.review'))->group(function () {
        Route::get('/site-requests', [\App\Http\Controllers\Api\Admin\SiteRequestController::class, 'index']);
        Route::patch('/site-requests/{id}', [\App\Http\Controllers\Api\Admin\SiteRequestController::class, 'update'])->whereNumber('id');
    });

    Route::middleware($can('verifications.review'))->group(function () {
        Route::get('/verifications', [VerificationReviewController::class, 'index']);
        Route::get('/verifications/{id}/selfie', [VerificationReviewController::class, 'selfie'])->whereNumber('id');
        Route::post('/verifications/{id}/approve', [VerificationReviewController::class, 'approve'])->whereNumber('id');
        Route::post('/verifications/{id}/reject', [VerificationReviewController::class, 'reject'])->whereNumber('id');
    });

    Route::middleware($can('awards.gifts'))->group(function () {
        Route::get('/awards', [AwardController::class, 'index']);
        Route::post('/awards/{id}/gift', [AwardController::class, 'gift'])->whereNumber('id');
    });

    Route::middleware($can('bookings.disputes'))->group(function () {
        Route::get('/bookings', [BookingDisputeController::class, 'index']);
        Route::post('/bookings/{id}/resolve', [BookingDisputeController::class, 'resolve'])->where('id', '[0-9A-Za-z]{26}');
    });

    Route::middleware($can('settings.manage'))->group(function () {
        $v = \App\Http\Controllers\Api\Admin\VehicleItemController::class;
        Route::get('/vehicle-items', [$v, 'index']);
        Route::post('/vehicle-items', [$v, 'store']);
        Route::patch('/vehicle-items/{id}', [$v, 'update'])->whereNumber('id');
        Route::delete('/vehicle-items/{id}', [$v, 'destroy'])->whereNumber('id');

        $s = \App\Http\Controllers\Api\Admin\SponsorController::class;
        Route::get('/sponsored', [$s, 'index']);
        Route::post('/sponsored', [$s, 'give']);
        Route::delete('/sponsored/{id}', [$s, 'stop'])->where('id', '[0-9a-z]{26}');
        Route::post('/sponsor-packages', [$s, 'storePackage']);
        Route::patch('/sponsor-packages/{id}', [$s, 'updatePackage'])->whereNumber('id');
        Route::delete('/sponsor-packages/{id}', [$s, 'destroyPackage'])->whereNumber('id');
    });

    Route::middleware($can('towns.manage'))->group(function () {
        Route::get('/towns', [AdminTownController::class, 'index']);
        Route::post('/towns/{id}/approve', [AdminTownController::class, 'approve'])->whereNumber('id');
        Route::post('/towns/{id}/merge', [AdminTownController::class, 'merge'])->whereNumber('id');
        Route::delete('/towns/{id}', [AdminTownController::class, 'destroy'])->whereNumber('id');
    });

    // Settings stay hidden ("not found") from staff without the permission; checked in the controller.
    Route::get('/settings', [SettingsController::class, 'index']);
    Route::patch('/settings', [SettingsController::class, 'update']);

    Route::middleware($can('staff.manage'))->group(function () {
        Route::post('/users/{id}/role', [AdminUserController::class, 'role'])->where('id', '[0-9A-Za-z]{26}');
        Route::get('/activity', ActivityController::class);
        Route::get('/staff', [StaffController::class, 'index']);
        Route::post('/staff', [StaffController::class, 'add']);
        Route::patch('/staff/{id}', [StaffController::class, 'update'])->where('id', '[0-9A-Za-z]{26}');
        Route::delete('/staff/{id}', [StaffController::class, 'remove'])->where('id', '[0-9A-Za-z]{26}');
        Route::post('/roles', [StaffController::class, 'createRole']);
        Route::patch('/roles/{id}', [StaffController::class, 'updateRole'])->whereNumber('id');
        Route::delete('/roles/{id}', [StaffController::class, 'deleteRole'])->whereNumber('id');
    });
});

// A shared sermon book: anyone with the link can read it (behind its PIN, if the author set one).
Route::get('/public/books/{token}', [\App\Http\Controllers\Api\SermonBookShareController::class, 'meta'])->where('token', '[a-z0-9]{10}')->middleware('throttle:300,60,get-public-book');
Route::get('/public/books/{token}/content', [\App\Http\Controllers\Api\SermonBookShareController::class, 'content'])->where('token', '[a-z0-9]{10}')->middleware('throttle:300,60,get-public-book-content');
Route::get('/public/books/{token}/cover', [\App\Http\Controllers\Api\SermonBookShareController::class, 'cover'])->where('token', '[a-z0-9]{10}')->middleware('throttle:600,60,get-public-book-cover');
Route::get('/public/books/{token}/pdf', [\App\Http\Controllers\Api\SermonBookShareController::class, 'pdf'])->where('token', '[a-z0-9]{10}')->middleware('throttle:20,60,get-public-book-pdf');
Route::get('/public/books/{token}/reviews', [\App\Http\Controllers\Api\SermonBookReviewController::class, 'index'])->where('token', '[a-z0-9]{10}')->middleware('throttle:120,60,get-public-book-reviews');
Route::post('/public/books/{token}/reviews', [\App\Http\Controllers\Api\SermonBookReviewController::class, 'store'])->where('token', '[a-z0-9]{10}')->middleware('throttle:10,60,post-public-book-reviews');
Route::get('/public/books/{token}/sale', [\App\Http\Controllers\Api\BookSalePublicController::class, 'offer'])->where('token', '[a-z0-9]{10}')->middleware('throttle:120,60,get-public-book-sale');
Route::get('/public/books/{token}/sale-cover', [\App\Http\Controllers\Api\BookSalePublicController::class, 'cover'])->where('token', '[a-z0-9]{10}')->middleware('throttle:600,60,get-public-book-sale-cover');
Route::post('/public/books/{token}/code', [\App\Http\Controllers\Api\BookDiscountController::class, 'check'])->where('token', '[a-z0-9]{10}')->middleware('throttle:20,60,post-public-book-code');
Route::post('/public/books/{token}/buy', [\App\Http\Controllers\Api\BookSalePublicController::class, 'buy'])->where('token', '[a-z0-9]{10}')->middleware('throttle:10,60,post-public-book-buy');
Route::post('/public/book-sales/{reference}/check', [\App\Http\Controllers\Api\BookSalePublicController::class, 'check'])->where('reference', 'BS-[A-Z0-9]{12}')->middleware('throttle:60,60,post-public-book-sale-check');
Route::get('/public/book-sales/{reference}/{download}/pdf', [\App\Http\Controllers\Api\BookSalePublicController::class, 'pdf'])->where(['reference' => 'BS-[A-Z0-9]{12}', 'download' => '[a-z0-9]{32}'])->middleware('throttle:20,60,get-public-book-sale-pdf');

// Transaction history: a person's own in Studio, and everything for staff who handle money.
Route::middleware(['auth:sanctum', 'throttle:api'])->get('/me/money', [\App\Http\Controllers\Api\MoneyController::class, 'index']);
Route::middleware(['auth:sanctum', EnsureStaff::class, RequireAdminSession::class, LogStaffAction::class, 'throttle:api', EnsurePermission::class.':money.confirm'])
    ->get('/admin/transactions', [\App\Http\Controllers\Api\Admin\TransactionController::class, 'index']);

// People who made an "I will be attending" flyer without registering, for the organiser.
Route::middleware(['auth:sanctum', 'throttle:api'])->get('/me/events/{id}/flyer-guests', [\App\Http\Controllers\Api\EventController::class, 'flyerGuests']);

// Where a short link leads.
Route::middleware('throttle:240,1,short-link')->get('/short/{code}', [\App\Http\Controllers\Api\PublicEventController::class, 'short']);

// Whether a short link is free, asked while the organiser types.
Route::middleware(['auth:sanctum', 'throttle:120,1,short-check'])->get('/me/short-link', [\App\Http\Controllers\Api\EventController::class, 'shortCheck']);

// Fill with AI: a draft event or form from a flyer and a few words.
Route::middleware(['auth:sanctum', 'throttle:5,1,event-ai-fill'])->post('/me/event-ai-fill', [\App\Http\Controllers\Api\EventAiController::class, 'fill']);

// Anyone can check a ticket code. Door staff use their link's secret instead of a sign-in.
Route::get('/tickets/{code}/check', [\App\Http\Controllers\Api\TicketCheckController::class, 'show'])->where('code', '[A-Za-z0-9]{10}')->middleware('throttle:600,1,get-tickets-check');
Route::get('/door/list', [\App\Http\Controllers\Api\DoorController::class, 'list'])->middleware('throttle:1200,1,get-door-list');
Route::post('/door/scans', [\App\Http\Controllers\Api\DoorController::class, 'scans'])->middleware('throttle:1200,1,post-door-scans');
Route::post('/door/undo', [\App\Http\Controllers\Api\DoorController::class, 'undo'])->middleware('throttle:120,1,post-door-undo');
Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::post('/me/events/{id}/door', [\App\Http\Controllers\Api\DoorController::class, 'store'])->where('id', '[0-9A-Za-z]{26}');
    Route::delete('/me/events/{id}/door', [\App\Http\Controllers\Api\DoorController::class, 'destroy'])->where('id', '[0-9A-Za-z]{26}');
});

// Team access: who else may work on an owner's events and websites, and the sign-in code setting.
Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    $team = \App\Http\Controllers\Api\TeamController::class;
    Route::get('/me/team', [$team, 'index']);
    Route::post('/me/team', [$team, 'store'])->middleware('throttle:10,60,post-me-team');
    Route::get('/me/team/doors', [$team, 'doors']);
    Route::post('/me/team/invites/{id}/accept', [$team, 'accept'])->where('id', '[0-9]{1,18}');
    Route::delete('/me/team/memberships/{id}', [$team, 'leave'])->where('id', '[0-9]{1,18}');
    Route::patch('/me/team/{id}', [$team, 'update'])->where('id', '[0-9]{1,18}');
    Route::delete('/me/team/{id}', [$team, 'destroy'])->where('id', '[0-9]{1,18}');
    Route::post('/me/two-step/code', [AuthController::class, 'twoStepCode'])->middleware('throttle:5,10,post-me-two-step-code');
    Route::put('/me/two-step', [AuthController::class, 'twoStepSet'])->middleware('throttle:10,10,put-me-two-step');
});
