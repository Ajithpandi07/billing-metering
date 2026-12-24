<?php

namespace App\Providers;

use App\Billing\BillingActor;
use App\Billing\PriceList;
use App\Models\Plan;
use App\Models\PlanVersion;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Plan::saved(fn (Plan $plan) => PriceList::invalidate($plan->merchant_id));
        Plan::deleted(fn (Plan $plan) => PriceList::invalidate($plan->merchant_id));
        PlanVersion::created(fn (PlanVersion $price) => PriceList::invalidate($price->merchant_id));

        RateLimiter::for('billing', fn ($request) => Limit::perMinute(120)->by(
            $request->attributes->get(BillingActor::class)->reference
        ));
    }
}
