<?php

namespace App\Providers;

use App\Models\Listing;
use App\Services\Identity\DojahProvider;
use App\Services\Identity\FakeProvider;
use App\Services\Identity\IdentityProvider;
use App\Services\Payments\FakePaymentProvider;
use App\Services\Payments\PaymentProvider;
use App\Services\Payments\VfdPaymentProvider;
use App\Models\Message;
use App\Models\User;
use App\Support\ClientIp;
use App\Http\Middleware\ActForTeam;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Buy now payments (VFD live; a fake one for local testing).
        $this->app->singleton(PaymentProvider::class, function ($app) {
            if (config('rezlify.payments.provider') === 'vfd') {
                return new VfdPaymentProvider;
            }
            if ($app->isProduction()) {
                throw new \RuntimeException('Set PAYMENT_PROVIDER=vfd in production.');
            }

            return new FakePaymentProvider;
        });

        // Seller verification provider (Dojah live; a fake one for local testing).
        $this->app->singleton(IdentityProvider::class, function ($app) {
            $driver = config('rezlify.verification.provider');
            if ($driver === 'dojah') {
                return new DojahProvider;
            }
            if ($driver === 'paystack') {
                return new \App\Services\Identity\PaystackProvider;
            }
            if ($app->isProduction()) {
                throw new \RuntimeException('Set IDENTITY_PROVIDER=dojah or paystack in production.');
            }

            return new FakeProvider;
        });
    }

    public function boot(): void
    {
        // A team member working for an owner (see App\Support\Team).
        $this->app->make(Kernel::class)->appendMiddlewareToGroup('api', ActForTeam::class);

        // Store short names ("listing", "user") instead of class names in polymorphic
        // columns (reports, notifications, access tokens). Safer and easier to rename later.
        Relation::enforceMorphMap([
            'user' => User::class,
            'listing' => Listing::class,
            'message' => Message::class,
        ]);

        // In development, shout about N+1 queries and typos in attribute names.
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventAccessingMissingAttributes(! $this->app->isProduction());

        // Sign in / register / Google: slow down password guessing and sign-up spam.
        RateLimiter::for('auth', function (Request $request) {
            $email = strtolower((string) $request->input('email'));
            $ip = ClientIp::from($request);

            return [
                Limit::perMinute(10)->by('auth-ip:'.$ip),
                Limit::perMinute(5)->by('auth-email:'.$email.'|'.$ip),
            ];
        });

        // Posting ads: stops spam floods while leaving plenty of room for real shops.
        RateLimiter::for('post-ad', fn (Request $request) => Limit::perHour(30)->by('post-ad:'.$request->user()?->id));

        // Chat: plenty for a real conversation, too few for spam blasts.
        RateLimiter::for('chat', fn (Request $request) => [
            Limit::perMinute(30)->by('chat-min:'.$request->user()?->id),
            Limit::perDay(1000)->by('chat-day:'.$request->user()?->id),
        ]);

        // Starting calls: stops ring-spam.
        RateLimiter::for('calls', fn (Request $request) => [
            Limit::perMinute(6)->by('calls-min:'.$request->user()?->id),
            Limit::perHour(60)->by('calls-hour:'.$request->user()?->id),
        ]);

        // Verification checks cost money per call: a few honest retries, no brute-forcing BVNs.
        RateLimiter::for('verify', fn (Request $request) => [
            Limit::perHour(6)->by('verify-hour:'.$request->user()?->id),
            Limit::perDay(15)->by('verify-day:'.$request->user()?->id),
        ]);

        // Looking up a bank account name as the seller types.
        RateLimiter::for('verify-lookup', fn (Request $request) => Limit::perHour(30)->by('verify-lookup:'.$request->user()?->id));

        // Placing orders: generous for real buyers, stops someone locking up a seller's stock.
        RateLimiter::for('orders', fn (Request $request) => [
            Limit::perMinute(5)->by('orders-min:'.$request->user()?->id),
            Limit::perHour(30)->by('orders-hour:'.$request->user()?->id),
        ]);

        // General API limit.
        // Reports: enough for real problems, not enough to flood moderators or bury a rival's ads.
        RateLimiter::for('reports', fn (Request $request) => [
            Limit::perMinute(5)->by('reports-min:'.$request->user()?->id),
            Limit::perDay(30)->by('reports-day:'.$request->user()?->id),
        ]);

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->id ?: ClientIp::from($request)));

        // Event pages and booking are counted for each visitor, not for the website's server that passes them on.
        // Mobile networks put many people behind one address, so these are roomy: the waiting line holds the pace.
        RateLimiter::for('event-view', fn (Request $request) => Limit::perMinute(600)->by(ClientIp::from($request)));
        RateLimiter::for('event-line', fn (Request $request) => Limit::perMinute(300)->by(ClientIp::from($request)));
        RateLimiter::for('event-book', fn (Request $request) => Limit::perMinute(120)->by(ClientIp::from($request)));
        RateLimiter::for('event-ticket', fn (Request $request) => Limit::perMinute(120)->by(ClientIp::from($request)));
        RateLimiter::for('event-paid', fn (Request $request) => Limit::perMinutes(10, 300)->by(ClientIp::from($request)));
    }
}
