<?php

namespace NarpatBishnoi\UserDiscounts;

use NarpatBishnoi\UserDiscounts\Services\DiscountManager;
use Illuminate\Support\ServiceProvider;

class DiscountsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/discounts.php', 'discounts');

        $this->app->singleton('acme.user-discounts', function () {
            return new DiscountManager();
        });
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/discounts.php' => config_path('discounts.php'),
        ], 'config');

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
