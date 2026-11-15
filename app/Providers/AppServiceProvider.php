<?php

namespace App\Providers;

use App\Models\Listing;
use App\Models\Message;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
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
    }
}
